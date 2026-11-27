"""Local/manual infrastructure tooling. No remote transport or implicit activation."""
import argparse
import configparser
import hashlib
import json
import os
from pathlib import Path
import re
import shutil
import socket
import stat
import subprocess
import sys

BASE = Path(__file__).resolve().parents[1]
CONFIG_KEYS = {
    'expected_host', 'wp_fpm_binary', 'wp_php_version', 'api_fpm_socket',
    'certificate_directory', 'database_admin_option_file', 'backup_option_file',
    'existing_databases', 'restic_environment_file', 'alert_command',
    'min_free_disk_gib', 'min_available_memory_mib',
}
DATABASES = {'mrhba_wp_live': 'mrhba_wp', 'mrhba_tours_live': 'mrhba_tours', 'mrhba_crm': 'mrhba_crm'}
ACCOUNTS = ('mrhba-wp', 'mrhba-crm')


class Refused(RuntimeError):
    pass


def require(ok, message):
    if not ok:
        raise Refused(message)


def run(args, *, data=None, env=None):
    # Never propagate stderr, command arguments, SQL or credentials to a report.
    result = subprocess.run(args, input=data, text=True, capture_output=True, env=env, check=False)
    require(result.returncode == 0, 'Command failed: ' + Path(args[0]).name)
    return result.stdout


def no_symlinks(path):
    path = Path(path)
    require(path.is_absolute() and '..' not in path.parts, 'Unsafe absolute path')
    for parent in (path, *path.parents):
        require(not parent.is_symlink(), 'Symlink not allowed on managed path')
    return path


def private_file(path):
    path = no_symlinks(path)
    info = path.stat()
    require(stat.S_ISREG(info.st_mode) and info.st_uid == 0, 'Private root-owned file required')
    require(info.st_mode & 0o077 == 0, 'Private file must not be group/world accessible')
    for parent in path.parents:
        require(parent.stat().st_mode & 0o022 == 0, 'Writable private-file ancestor')
    return path


def config(path):
    value = json.loads(Path(path).read_text())
    require(isinstance(value, dict) and set(value) == CONFIG_KEYS, 'Unexpected configuration keys')
    require(value['expected_host'] == 'vps.mrhbazhni.com', 'Unexpected host')
    for key in ('wp_fpm_binary', 'api_fpm_socket', 'certificate_directory', 'database_admin_option_file',
                'backup_option_file', 'restic_environment_file'):
        require(isinstance(value[key], str) and re.fullmatch(r'/[A-Za-z0-9_./-]+', value[key]), 'Invalid path: ' + key)
        require('..' not in Path(value[key]).parts, 'Parent path prohibited')
    require(value['wp_php_version'] in ('8.3', '8.4', '8.5'), 'Unsupported PHP version choice')
    require(isinstance(value['existing_databases'], list) and len(value['existing_databases']) == 2,
            'Exactly the existing OPS and API DB names are required')
    require(all(isinstance(x, str) and re.fullmatch(r'[a-z][a-z0-9_]{0,63}', x)
                for x in value['existing_databases']), 'Resolve existing DB placeholders')
    require(len(set(value['existing_databases']) | set(DATABASES)) == 5, 'Database names must be distinct')
    require(isinstance(value['alert_command'], list) and len(value['alert_command']) == 1
            and re.fullmatch(r'/[A-Za-z0-9_./-]+', value['alert_command'][0]), 'Use one existing local alert helper')
    require(type(value['min_free_disk_gib']) is int and value['min_free_disk_gib'] >= 20, 'Disk budget too small')
    require(type(value['min_available_memory_mib']) is int and value['min_available_memory_mib'] >= 1200,
            'Memory reserve too small')
    return value


def authorize(args, operation, cfg):
    require(args.apply and args.authorize == operation, 'Explicit matching --apply --authorize required')
    require(os.geteuid() == 0, 'Root required for manual host operation')
    require(socket.getfqdn() == cfg['expected_host'], 'Host identity mismatch')
    private_file(args.config)
    require('REPLACE' not in json.dumps(cfg), 'Resolve configuration placeholders')


def write_once(path, content, mode=0o640):
    path = no_symlinks(path)
    if path.exists():
        require(path.is_file() and path.read_bytes() == content, 'Different existing file: ' + str(path))
        require(stat.S_IMODE(path.stat().st_mode) == mode and path.stat().st_uid == 0,
                'Existing file ownership/mode mismatch')
        return
    # No overwrite, including a competing invocation.
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, mode)
    os.fchmod(fd, mode)
    with os.fdopen(fd, 'wb') as stream:
        stream.write(content)
        stream.flush()
        os.fsync(stream.fileno())


def directory(path, user='root', mode=0o750, group=None):
    import pwd
    import grp
    entry = pwd.getpwnam(user)
    gid = grp.getgrnam(group).gr_gid if group else entry.pw_gid
    path = no_symlinks(path)
    if path.exists():
        info = path.stat()
        require(path.is_dir() and info.st_uid == entry.pw_uid and info.st_gid == gid and stat.S_IMODE(info.st_mode) == mode,
                'Existing directory ownership/mode mismatch: ' + str(path))
        return
    path.mkdir(mode=mode)
    os.chown(path, entry.pw_uid, gid)
    os.chmod(path, mode)


def account(name):
    import pwd
    try:
        entry = pwd.getpwnam(name)
        require(entry.pw_shell == '/sbin/nologin' and entry.pw_dir == '/nonexistent', 'Existing account mismatch')
        require(os.getgrouplist(name, entry.pw_gid) == [entry.pw_gid], 'Unexpected supplementary groups')
    except KeyError:
        run(['useradd', '--system', '--user-group', '--no-create-home', '--home-dir', '/nonexistent',
             '--shell', '/sbin/nologin', name])


def host_prepare(cfg):
    require(run(['getenforce']).strip() == 'Enforcing', 'SELinux must remain Enforcing')
    require(run([cfg['wp_fpm_binary'], '--version']).startswith('PHP ' + cfg['wp_php_version'] + '.'),
            'Chosen isolated PHP binary/version not available')
    require(shutil.disk_usage('/srv/mrhba').free >= cfg['min_free_disk_gib'] * 1024**3, 'Insufficient free disk')
    memory = re.search(r'^MemAvailable:\s+(\d+)', Path('/proc/meminfo').read_text(), re.M)
    require(memory and int(memory[1]) >= cfg['min_available_memory_mib'] * 1024, 'Insufficient available memory')
    # Do not chmod/chown existing OPS/API infrastructure or parent trees.
    for root in ('/srv/mrhba/apps', '/srv/mrhba/releases', '/srv/mrhba/shared', '/srv/mrhba/shared/logs', '/etc/mrhba'):
        require(no_symlinks(root).is_dir(), 'Existing baseline directory missing')
    for user in ACCOUNTS:
        account(user)
    directory('/etc/mrhba/wordpress', group='mrhba-wp')
    directory('/etc/mrhba/crm', group='mrhba-crm')
    directory('/etc/mrhba/infra-extension-v2')
    directory('/etc/mrhba/infra-extension-v2/candidates')
    for app, user in (('wordpress', 'mrhba-wp'), ('crm', 'mrhba-crm')):
        directory('/srv/mrhba/apps/' + app, mode=0o755)
        directory('/srv/mrhba/releases/' + app, mode=0o755)
        directory('/srv/mrhba/shared/' + app, mode=0o755)
        for child in ('private', 'sessions', 'cache'):
            directory('/srv/mrhba/shared/' + app + '/' + child, user)
        directory('/srv/mrhba/shared/' + app + '/logs', group=user)
    directory('/srv/mrhba/shared/logs/wordpress', group='nginx')
    # A web worker may append its PHP log, but cannot replace files opened by root.
    import pwd
    worker = pwd.getpwnam('mrhba-wp')
    log = no_symlinks('/srv/mrhba/shared/wordpress/logs/php-errors.log')
    if not log.exists():
        fd = os.open(log, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
        os.fchown(fd, worker.pw_uid, worker.pw_gid)
        os.fchmod(fd, 0o600)
        os.close(fd)
    else:
        require(log.is_file() and log.stat().st_uid == worker.pw_uid and stat.S_IMODE(log.stat().st_mode) == 0o600,
                'Unexpected PHP log ownership/mode')
    directory('/srv/mrhba/shared/wordpress/uploads', 'mrhba-wp', 0o755)
    directory('/srv/mrhba/shared/crm/private/organizations', 'mrhba-crm')
    directory('/srv/mrhba/shared/infra-extension-v2', mode=0o700)


def render(cfg, out):
    out = no_symlinks(out)
    out.mkdir(mode=0o750, parents=True, exist_ok=True)
    values = {'WP_FPM_BINARY': cfg['wp_fpm_binary'], 'API_SOCKET': cfg['api_fpm_socket'],
              'CERT_DIRECTORY': cfg['certificate_directory']}
    for path in sorted((BASE / 'templates').rglob('*.in')):
        content = path.read_text()
        for name, value in values.items():
            content = content.replace('@@' + name + '@@', value)
        require('@@' not in content, 'Unresolved template token')
        target = out / path.relative_to(BASE / 'templates').with_suffix('')
        no_symlinks(target)
        target.parent.mkdir(mode=0o750, parents=True, exist_ok=True)
        write_once(target, content.encode(), 0o640)


def client_option_file(path):
    path = private_file(path)
    parser = configparser.ConfigParser(interpolation=None)
    parser.read_string(path.read_text())
    require(parser.sections() == ['client'], 'Only an explicit [client] options section is accepted')
    options = dict(parser['client'])
    require(set(options) <= {'host', 'port', 'user', 'password', 'protocol', 'socket'}, 'Unsafe client option')
    require(options.get('host') in ('127.0.0.1', 'localhost') and options.get('user'), 'Explicit local DB identity required')
    require(options.get('protocol', '').lower() in ('tcp', 'socket'), 'Explicit local protocol required')
    if options['protocol'].lower() == 'tcp':
        require(options['host'] == '127.0.0.1' and options.get('port', '3306') == '3306', 'Local TCP only')
    else:
        require(options['host'] == 'localhost' and options.get('socket', '').startswith(('/run/', '/var/lib/mysql/')),
                'Explicit local MariaDB socket required')
    return path


def sql(admin, statement):
    return run(['mariadb', '--defaults-file=' + str(client_option_file(admin)), '--batch', '--skip-column-names'], data=statement)


def db_prepare(cfg):
    admin = cfg['database_admin_option_file']
    require(sql(admin, 'SELECT VERSION();').startswith('11.8.'), 'Expected local MariaDB 11.8')
    require(sql(admin, 'SELECT @@hostname;').strip() == cfg['expected_host'].split('.')[0]
            or sql(admin, 'SELECT @@hostname;').strip() == cfg['expected_host'], 'DB host mismatch')
    for db, user in DATABASES.items():
        grantee = "'" + ("'" + user + "'@'127.0.0.1'").replace("'", "''") + "'"
        secret = private_file('/etc/mrhba/secrets/' + user + '.password').read_text().rstrip('\n')
        require(re.fullmatch(r'[A-Za-z0-9_-]{32,128}', secret), 'Use a generated external DB password')
        # No password reset, takeover, broadening or cleanup of an existing principal.
        existing = sql(admin, "SELECT Host FROM mysql.user WHERE User='" + user + "';").splitlines()
        grants = 'SELECT,INSERT,UPDATE,DELETE'
        if not existing:
            require(sql(admin, "SELECT COUNT(*) FROM information_schema.SCHEMATA WHERE SCHEMA_NAME='" + db + "';").strip() == '0',
                    'Unowned existing DB; review before adoption')
            password_hash = '*' + hashlib.sha1(hashlib.sha1(secret.encode()).digest()).hexdigest().upper()
            sql(admin, "CREATE DATABASE IF NOT EXISTS `" + db + "` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;\n"
                "CREATE USER IF NOT EXISTS '" + user + "'@'127.0.0.1' IDENTIFIED VIA mysql_native_password USING '" + password_hash + "';\n"
                "GRANT " + grants + " ON `" + db + "`.* TO '" + user + "'@'127.0.0.1';")
        else:
            require(existing == ['127.0.0.1'], 'Unexpected principal host')
        actual = sql(admin, "SELECT TABLE_SCHEMA,PRIVILEGE_TYPE FROM information_schema.SCHEMA_PRIVILEGES "
                     'WHERE GRANTEE=' + grantee + ' ORDER BY PRIVILEGE_TYPE;')
        require(actual.splitlines() == [db + '\t' + x for x in ('DELETE', 'INSERT', 'SELECT', 'UPDATE')],
                'Unexpected schema privileges; do not repair automatically')
        require(sql(admin, 'SELECT COUNT(*) FROM information_schema.USER_PRIVILEGES WHERE GRANTEE=' + grantee
                    + " AND PRIVILEGE_TYPE<>'USAGE';").strip() == '0', 'Global privileges forbidden')
        for table in ('TABLE_PRIVILEGES', 'COLUMN_PRIVILEGES'):
            require(sql(admin, 'SELECT COUNT(*) FROM information_schema.' + table + ' WHERE GRANTEE='
                        + grantee + ';').strip() == '0', 'Unexpected granular grants')
        require(sql(admin, "SELECT COUNT(*) FROM mysql.procs_priv WHERE User='" + user + "';").strip() == '0',
                'Unexpected routine grants')
        for table in ('roles_mapping', 'proxies_priv'):
            require(sql(admin, 'SELECT COUNT(*) FROM mysql.' + table + " WHERE User='" + user + "';").strip() == '0',
                    'Unexpected role/proxy grant')
        # Authenticate with the supplied credential without exposing it in argv or on disk.
        result = run(['mariadb', '--no-defaults', '--protocol=TCP', '--host=127.0.0.1', '--user=' + user,
                      '--batch', '--skip-column-names', db], data='SELECT DATABASE();',
                     env={**os.environ, 'MYSQL_PWD': secret})
        require(result.strip() == db, 'Credential or DB identity mismatch')


def swap_prepare():
    path = no_symlinks('/srv/mrhba/shared/infra-extension-v2/emergency.swap')
    if path.exists():
        require(path.stat().st_uid == 0 and stat.S_IMODE(path.stat().st_mode) == 0o600
                and path.stat().st_size == 2 * 1024**3, 'Existing swap candidate mismatch')
        require(run(['blkid', '-p', '-s', 'TYPE', '-o', 'value', str(path)]).strip() == 'swap', 'Not an owned swap file')
        return
    require(shutil.disk_usage(path.parent).free >= 4 * 1024**3, 'Insufficient swap headroom')
    fd = os.open(path, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, 'wb') as stream:
        block = bytes(1024 * 1024)
        for _ in range(2048):
            stream.write(block)
    run(['mkswap', str(path)])
    # Intentionally no swapon, fstab change, sysctl or service start.


def main(argv=None):
    p = argparse.ArgumentParser(description=__doc__)
    p.add_argument('operation', choices=['prepare-host', 'prepare-databases', 'prepare-swap', 'render', 'backup', 'health', 'restore', 'alert'])
    p.add_argument('--config', default=str(BASE / 'config.json'))
    p.add_argument('--apply', action='store_true')
    p.add_argument('--authorize', default='')
    p.add_argument('--output')
    p.add_argument('--snapshot')
    args = p.parse_args(argv)
    if not args.apply:
        print(json.dumps({'mode': 'DRY_RUN', 'operation': args.operation, 'mutation': False,
                          'required_authorization': args.operation, 'services_started': 0}))
        return 0
    cfg = config(args.config)
    authorize(args, args.operation, cfg)
    if args.operation == 'prepare-host':
        host_prepare(cfg)
    elif args.operation == 'prepare-databases':
        db_prepare(cfg)
    elif args.operation == 'prepare-swap':
        swap_prepare()
    elif args.operation == 'render':
        require(args.output == '/etc/mrhba/infra-extension-v2/candidates', 'Render only into inactive candidates')
        render(cfg, args.output)
    elif args.operation == 'alert':
        from backup import notify
        notify(cfg, 'MRHBA_INFRA_V2_SERVICE_FAILED')
    else:
        from backup import execute
        execute(args, cfg)
    print(json.dumps({'operation': args.operation, 'result': 'COMPLETED', 'production_qualified': False}))
    return 0


if __name__ == '__main__':
    try:
        sys.exit(main())
    except Exception:
        # Even unexpected DB/client/parser errors must not disclose private values.
        print('REFUSED_OR_FAILED: consult the targeted runbook; no secret details emitted.', file=sys.stderr)
        sys.exit(1)
