import contextlib
import copy
import io
import json
import os
from pathlib import Path
import secrets
import sys
import tempfile
import types
import unittest
from unittest.mock import patch

sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'lib'))
import extension as e
import backup as b


def configuration():
    c = json.loads((e.BASE / 'config.example.json').read_text())
    c.update(wp_fpm_binary='/usr/sbin/php-fpm', api_fpm_socket='/run/api.sock',
             existing_databases=['mrhba_ops', 'mrhba_api'], alert_command=['/usr/local/sbin/existing-alert'])
    return c


class Guards(unittest.TestCase):
    def test_every_default_operation_has_zero_io(self):
        for operation in ('prepare-host', 'prepare-databases', 'prepare-swap', 'render', 'backup', 'health', 'restore', 'alert'):
            with self.subTest(operation=operation), patch.object(e, 'run') as command, patch.object(e, 'config') as cfg:
                with contextlib.redirect_stdout(io.StringIO()) as out:
                    self.assertEqual(0, e.main([operation]))
                self.assertFalse(json.loads(out.getvalue())['mutation'])
                command.assert_not_called()
                cfg.assert_not_called()

    def test_wrong_authorization_rejected(self):
        args = types.SimpleNamespace(apply=True, authorize='backup', config='/absent')
        with self.assertRaises(e.Refused):
            e.authorize(args, 'prepare-host', configuration())

    def test_non_root_rejected(self):
        with patch('os.geteuid', return_value=1000), self.assertRaises(e.Refused):
            e.authorize(types.SimpleNamespace(apply=True, authorize='render'), 'render', configuration())

    def test_wrong_host_rejected(self):
        with patch('os.geteuid', return_value=0), patch('socket.getfqdn', return_value='other'), self.assertRaises(e.Refused):
            e.authorize(types.SimpleNamespace(apply=True, authorize='render'), 'render', configuration())

    def test_config_rejects_unknown_or_unresolved(self):
        variants = [configuration(), configuration(), configuration(), configuration()]
        variants[0]['extra'] = 'bad'
        variants[1]['existing_databases'][0] = 'bad;DROP'
        variants[2]['existing_databases'][1] = 'mrhba_wp_live'
        variants[3]['min_free_disk_gib'] = 1
        for value in variants:
            with self.subTest(value=value), patch.object(Path, 'read_text', return_value=json.dumps(value)), self.assertRaises(e.Refused):
                e.config('/fake')

    def test_config_valid(self):
        with patch.object(Path, 'read_text', return_value=json.dumps(configuration())):
            self.assertEqual(configuration(), e.config('/fake'))

    def test_write_once_is_byte_idempotent(self):
        with tempfile.TemporaryDirectory() as folder:
            path = Path(folder) / 'candidate'
            old = os.umask(0o077)
            try:
                e.write_once(path, b'safe', 0o640)
            finally:
                os.umask(old)
            before = path.stat().st_mtime_ns
            e.write_once(path, b'safe', 0o640)
            self.assertEqual(before, path.stat().st_mtime_ns)
            with self.assertRaises(e.Refused):
                e.write_once(path, b'different', 0o640)
            self.assertEqual(b'safe', path.read_bytes())

    def test_symlink_and_traversal_rejected(self):
        with tempfile.TemporaryDirectory() as folder:
            link = Path(folder) / 'link'
            link.symlink_to('/etc')
            for path in (link / 'file', Path(folder) / '..' / 'file'):
                with self.subTest(path=path), self.assertRaises(e.Refused):
                    e.no_symlinks(path)

    def test_render_is_inactive_and_idempotent(self):
        with tempfile.TemporaryDirectory() as folder:
            e.render(configuration(), folder)
            first = {str(p): p.read_bytes() for p in Path(folder).rglob('*') if p.is_file()}
            self.assertEqual(11, len(first))
            e.render(configuration(), folder)
            self.assertEqual(first, {str(p): p.read_bytes() for p in Path(folder).rglob('*') if p.is_file()})
            self.assertTrue(all(b'@@' not in value for value in first.values()))

    def test_private_file_rejects_world_readable(self):
        with tempfile.NamedTemporaryFile() as file:
            os.chmod(file.name, 0o644)
            with self.assertRaises(e.Refused):
                e.private_file(file.name)

    def test_client_options_reject_remote_or_init(self):
        for content in ('[client]\nhost=remote\nuser=qa\nprotocol=tcp\n',
                        '[client]\nhost=127.0.0.1\nuser=qa\nprotocol=tcp\ninit-command=DELETE\n'):
            with tempfile.NamedTemporaryFile(mode='w+') as file:
                file.write(content)
                file.flush()
                with patch.object(e, 'private_file', return_value=Path(file.name)), self.assertRaises(e.Refused):
                    e.client_option_file(file.name)

    def test_host_never_changes_ops_or_api(self):
        cfg = configuration()
        commands = []
        def command(args):
            commands.append(args)
            return 'Enforcing' if args == ['getenforce'] else 'PHP 8.3.30 (fpm-fcgi)'
        with patch.object(e, 'run', side_effect=command), patch.object(e.shutil, 'disk_usage', return_value=types.SimpleNamespace(free=100*1024**3)), \
             patch.object(Path, 'read_text', return_value='MemAvailable: 3000000 kB'), patch.object(Path, 'is_dir', return_value=True), \
             patch.object(e, 'account') as account, patch.object(e, 'directory') as directory, \
             patch('pwd.getpwnam', return_value=types.SimpleNamespace(pw_uid=0, pw_gid=0)), \
             patch.object(Path, 'exists', return_value=True), patch.object(Path, 'is_file', return_value=True), \
             patch.object(Path, 'stat', return_value=types.SimpleNamespace(st_uid=0, st_mode=0o600)):
            e.host_prepare(cfg)
            self.assertEqual(2, account.call_count)
            self.assertFalse(any('/ops' in call.args[0] or '/api' in call.args[0] for call in directory.call_args_list))
            self.assertEqual(2, len(commands))


class Database(unittest.TestCase):
    def simulate(self, existing=False, bad_grants=False):
        calls = []
        def sql(admin, query):
            calls.append(query)
            if 'VERSION()' in query: return '11.8.6'
            if '@@hostname' in query: return 'vps'
            if 'SELECT Host' in query: return '127.0.0.1' if existing else ''
            if 'TABLE_SCHEMA,PRIVILEGE_TYPE' in query:
                user = next(u for u in e.DATABASES.values() if "''" + u + "''" in query)
                db = next(d for d, u in e.DATABASES.items() if u == user)
                return '\n'.join(db+'\t'+x for x in ('DELETE', 'INSERT', 'SELECT', 'UPDATE')) + ('\nother\tSELECT' if bad_grants else '')
            return '0' if 'COUNT(*)' in query else ''
        secret = secrets.token_urlsafe(36)
        fake = types.SimpleNamespace(read_text=lambda: secret)
        with patch.object(e, 'sql', side_effect=sql), patch.object(e, 'private_file', return_value=fake), \
             patch.object(e, 'run', side_effect=lambda args, **kw: args[-1]):
            e.db_prepare(configuration())
        return calls, secret

    def test_creation_is_scoped_and_never_exposes_password(self):
        calls, secret = self.simulate()
        creates = [q for q in calls if 'CREATE DATABASE' in q]
        self.assertEqual(3, len(creates))
        self.assertTrue(all('IF NOT EXISTS' in q and '@' in q for q in creates))
        self.assertTrue(all(secret not in q for q in calls))
        self.assertFalse(any('DROP ' in q or 'ALTER USER' in q or '*.*' in q for q in calls))

    def test_existing_principals_never_mutated(self):
        calls, _ = self.simulate(existing=True)
        self.assertFalse(any('CREATE ' in q or 'GRANT ' in q for q in calls))

    def test_extra_grants_rejected(self):
        with self.assertRaises(e.Refused):
            self.simulate(existing=True, bad_grants=True)


class Backup(unittest.TestCase):
    def test_dump_one_transaction_all_five_schemas(self):
        cfg = configuration()
        process = types.SimpleNamespace(stdout=io.BytesIO(b'CREATE TABLE sample(id int);\n-- Dump completed on QA\n'),
                                        wait=lambda: 0, poll=lambda: 0)
        with tempfile.TemporaryDirectory() as folder, patch.object(b, 'ROOT', Path(folder)), \
             patch.object(b, 'client_option_file', return_value=Path('/fake/option')), \
             patch.object(b, 'run', side_effect=['\n'.join(list(e.DATABASES) + cfg['existing_databases']), '0']), \
             patch.object(b.shutil, 'disk_usage', return_value=types.SimpleNamespace(free=100*1024**3)), \
             patch.object(b.subprocess, 'Popen', return_value=process) as execute, \
             patch.object(Path, 'read_bytes', side_effect=AssertionError('Must not load a full dump into RAM')):
            b.dump(cfg, Path(folder) / 'dump.partial')
            command = execute.call_args.args[0]
            self.assertEqual(1, command.count('--single-transaction'))
            self.assertIn('--routines', command)
            self.assertIn('--events', command)
            self.assertIn('--triggers', command)
            self.assertEqual(list(e.DATABASES) + cfg['existing_databases'], command[-5:])

    def test_dump_failure_or_truncated_footer_refused(self):
        cfg = configuration()
        for code in (0, 1):
            process = types.SimpleNamespace(stdout=io.BytesIO(b'truncated SQL'), wait=lambda: code, poll=lambda: code)
            with self.subTest(code=code), tempfile.TemporaryDirectory() as folder, patch.object(b, 'ROOT', Path(folder)), \
                 patch.object(b, 'client_option_file', return_value=Path('/fake/option')), \
                 patch.object(b, 'run', side_effect=['\n'.join(list(e.DATABASES) + cfg['existing_databases']), '0']), \
                 patch.object(b.shutil, 'disk_usage', return_value=types.SimpleNamespace(free=100*1024**3)), \
                 patch.object(b.subprocess, 'Popen', return_value=process), self.assertRaises(e.Refused):
                b.dump(cfg, Path(folder) / 'dump.partial')

    def test_nontransactional_table_refuses_dump(self):
        cfg = configuration()
        with patch.object(b, 'client_option_file', return_value=Path('/fake/option')), \
             patch.object(b, 'run', side_effect=['\n'.join(list(e.DATABASES) + cfg['existing_databases']), '1']), \
             patch.object(b.subprocess, 'Popen') as process, self.assertRaises(e.Refused):
            b.dump(cfg, Path('/must-not-be-created'))
        process.assert_not_called()

    def test_bad_dump_does_not_call_restic(self):
        with tempfile.TemporaryDirectory() as folder, patch.object(b, 'ROOT', Path(folder)), \
             patch.object(b, 'dump', side_effect=e.Refused('dump failed')), patch.object(b, 'run') as command:
            with self.assertRaises(e.Refused):
                b.backup(configuration(), {})
            command.assert_not_called()

    def test_backup_failure_never_notifies_success(self):
        with tempfile.TemporaryDirectory() as folder, patch.object(b, 'ROOT', Path(folder)), \
             patch.object(b, 'dump', side_effect=lambda cfg, target: target.write_bytes(b'complete')), \
             patch.object(Path, 'is_dir', return_value=True), patch.object(b, 'run', side_effect=e.Refused('restic failed')), \
             patch.object(b, 'notify') as notify:
            with self.assertRaises(e.Refused):
                b.backup(configuration(), {})
            notify.assert_not_called()

    def test_backup_only_invokes_additive_snapshot(self):
        with tempfile.TemporaryDirectory() as folder, patch.object(b, 'ROOT', Path(folder)), \
             patch.object(b, 'dump', side_effect=lambda cfg, target: target.write_bytes(b'complete')), \
             patch.object(Path, 'is_dir', return_value=True), patch.object(b, 'run') as command, patch.object(b, 'notify') as notify:
            b.backup(configuration(), {})
            args = command.call_args.args[0]
            self.assertEqual(['restic', 'backup'], args[:2])
            self.assertNotIn('/var/lib/mysql', args)
            self.assertIn('vps.mrhbazhni.com', args)
            notify.assert_called_once()

    def test_restore_refuses_latest_and_active_target(self):
        for snapshot, output in (('latest', '/srv/mrhba/shared/restore-tests/infra-v2-one'),
                                 ('a'*64, '/srv/mrhba/apps/wordpress/current')):
            with self.subTest(snapshot=snapshot), patch.object(b, 'run') as command, self.assertRaises(e.Refused):
                b.restore(types.SimpleNamespace(snapshot=snapshot, output=output), configuration(), {})
            command.assert_not_called()

    def test_stale_backup_health_fails(self):
        data = json.dumps([{'time': '2020-01-01T00:00:00Z'}])
        with patch.object(b.shutil, 'disk_usage', return_value=types.SimpleNamespace(free=100*1024**3)), \
             patch.object(b, 'run', side_effect=['Enforcing', data]), patch.object(b, 'notify') as notify:
            with self.assertRaises(e.Refused): b.health(configuration(), {})
            notify.assert_not_called()


class StaticSafety(unittest.TestCase):
    def test_no_service_start_or_destructive_automatic_command(self):
        code = (e.BASE / 'lib/extension.py').read_text() + (e.BASE / 'lib/backup.py').read_text()
        for forbidden in ('shell=True', "'swapon'", "'swapoff'", "'prune'", "'forget'", "'unlock'", "'systemctl'", "'ssh'", "'scp'"):
            with self.subTest(forbidden=forbidden): self.assertNotIn(forbidden, code)

    def test_city_root_block_and_upload_execution_block(self):
        text = (e.BASE / 'templates/nginx/wordpress-locations.conf.in').read_text()
        self.assertIn('location ^~ /city-tours-booking/ { return 403; }', text)
        self.assertIn('uploads|cache', text)
        self.assertIn('fastcgi_param HTTP_PROXY "";', text)
        self.assertNotIn('fastcgi_cache ', text)

    def test_python39_syntax(self):
        import ast
        for file in (e.BASE / 'lib').glob('*.py'):
            ast.parse(file.read_text(), feature_version=(3, 9))


if __name__ == '__main__':
    unittest.main()
