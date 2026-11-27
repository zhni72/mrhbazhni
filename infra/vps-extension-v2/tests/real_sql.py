"""New infrastructure SQL only, against an owned ephemeral Docker DB.

Filesystem credential and CLI transport ports are injected; the actual
db_prepare algorithm and all CREATE/GRANT/verification SQL are unchanged.
No OPS/API migrations or historical authentication suites are executed.
"""
import json
import os
import re
from pathlib import Path
import secrets
import subprocess
import sys
import time
import types
import uuid
from unittest.mock import patch

sys.dont_write_bytecode = True
sys.path.insert(0, str(Path(__file__).resolve().parents[1] / 'lib'))
import extension as e


def qualify(image, label):
    name = 'mrhba-infra-v2-sql-' + uuid.uuid4().hex
    password = secrets.token_urlsafe(40)
    credentials = {user: secrets.token_urlsafe(36) for user in e.DATABASES.values()}
    env = {**os.environ, 'MARIADB_ROOT_PASSWORD': password, 'MYSQL_PWD': password}
    queries = []
    checks = 0

    def command(args, data=None, environment=env, allow_failure=False):
        result = subprocess.run(['docker', *args], input=data, text=True, capture_output=True, env=environment)
        if result.returncode and not allow_failure:
            message = result.stderr
            for value in [password, *credentials.values()]:
                message = message.replace(value, '[REDACTED]')
            message = re.sub(r'\*[0-9A-Fa-f]{40}', '[REDACTED_HASH]', message)
            raise RuntimeError('Local SQL QA: ' + message[:800])
        return result

    def transport(args, *, data=None, env=None):
        queries.append(data or '')
        options = ['exec', '-i']
        if env is not None:
            options += ['--env', 'MYSQL_PWD']
        result = command(options + [name, *args], data, env if env is not None else environment)
        return result.stdout

    environment = env
    created = False
    try:
        command(['run', '-d', '--pull', 'never', '--name', name, '--label', label,
                 '--network', 'none', '--hostname', 'vps.mrhbazhni.com', '--memory', '512m',
                 '--tmpfs', '/var/lib/mysql:rw,size=384m', '--env', 'MARIADB_ROOT_PASSWORD', image])
        created = True
        for _ in range(120):
            # ping may return success despite rejected authentication. Require a
            # successful query over TCP, after the temporary bootstrap server.
            ready = command(['exec', '--env', 'MYSQL_PWD', name, 'mariadb', '--no-defaults',
                             '--protocol=TCP', '--host=127.0.0.1', '-uroot', '--batch',
                             '--skip-column-names', '-e', 'SELECT 1;'], allow_failure=True)
            if ready.returncode == 0 and ready.stdout.strip() == '1':
                break
            time.sleep(.5)
        else:
            raise RuntimeError('Local DB bootstrap timeout')
        command(['exec', '-i', name, 'sh', '-c', 'umask 077; cat > /tmp/qa-admin.cnf'],
                '[client]\nuser=root\npassword=' + password + '\n')
        cfg = json.loads((e.BASE / 'config.example.json').read_text())
        cfg['existing_databases'] = ['qa_ops_unused', 'qa_api_unused']
        fake_file = lambda path: types.SimpleNamespace(read_text=lambda: credentials[Path(path).stem])
        with patch.object(e, 'private_file', side_effect=fake_file), \
             patch.object(e, 'client_option_file', return_value='/tmp/qa-admin.cnf'), \
             patch.object(e, 'run', side_effect=transport):
            e.db_prepare(cfg)
            actual = e.sql('ignored', "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME IN ('mrhba_wp_live','mrhba_tours_live','mrhba_crm');")
            assert actual.strip() == '3'
            checks += 1
            before = len(queries)
            e.db_prepare(cfg)
            assert not any('CREATE ' in query or 'GRANT ' in query for query in queries[before:])
            checks += 1
            for db in e.DATABASES:
                e.sql('ignored', 'CREATE TABLE `' + db + '`.infra_qa(id INT PRIMARY KEY) ENGINE=InnoDB;')
            for db, user in e.DATABASES.items():
                user_env = {**os.environ, 'MYSQL_PWD': credentials[user]}
                prefix = ['exec', '-i', '--env', 'MYSQL_PWD', name, 'mariadb', '--no-defaults',
                          '--protocol=TCP', '--host=127.0.0.1', '--user=' + user]
                for other in e.DATABASES:
                    if other != db:
                        assert command(prefix, 'SELECT * FROM `' + other + '`.infra_qa;', user_env, True).returncode != 0
                        checks += 1
                assert command(prefix, 'CREATE TABLE `' + db + '`.must_not_create(id INT);', user_env, True).returncode != 0
                checks += 1
            e.sql('ignored', "GRANT SELECT ON mrhba_wp_live.* TO 'mrhba_tours'@'127.0.0.1';")
            try:
                e.db_prepare(cfg)
            except e.Refused:
                checks += 1
            else:
                raise RuntimeError('Excessive grant was not rejected')
        return {'result': 'PASS', 'real_sql_assertions': checks, 'scope': 'NEW_DATABASE_PRINCIPALS_ONLY',
                'filesystem_and_cli_ports': 'QA_INJECTED', 'historical_matrices_replayed': 0}
    finally:
        if created:
            command(['rm', '-f', name])
