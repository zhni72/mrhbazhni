"""Additive Restic integration: never changes retention or invokes prune/unlock."""
from datetime import datetime, timezone
import fcntl
import json
import os
from pathlib import Path
import re
import shlex
import shutil
import subprocess

from extension import DATABASES, private_file, client_option_file, no_symlinks, require, run

ROOT = Path('/srv/mrhba/shared/infra-extension-v2')
PATHS = [
    '/etc/mrhba', '/srv/mrhba/apps', '/srv/mrhba/releases/ops',
    '/srv/mrhba/releases/api', '/srv/mrhba/releases/wordpress',
    '/srv/mrhba/releases/crm', '/srv/mrhba/shared/ops', '/srv/mrhba/shared/api',
    '/srv/mrhba/shared/wordpress', '/srv/mrhba/shared/crm',
]


def restic_env(cfg):
    values = {}
    allowed = {'RESTIC_REPOSITORY', 'RESTIC_REPOSITORY_FILE', 'RESTIC_PASSWORD_FILE',
               'AWS_ACCESS_KEY_ID', 'AWS_SECRET_ACCESS_KEY', 'AWS_SESSION_TOKEN',
               'B2_ACCOUNT_ID', 'B2_ACCOUNT_KEY', 'RESTIC_CACHE_DIR'}
    for line in private_file(cfg['restic_environment_file']).read_text().splitlines():
        if not line.strip() or line.lstrip().startswith('#'):
            continue
        key, sep, value = line.partition('=')
        require(sep and key in allowed and key not in values, 'Invalid Restic environment adapter')
        tokens = shlex.split(value, comments=False)
        require(len(tokens) == 1 and '\n' not in tokens[0], 'Use simple EnvironmentFile syntax')
        values[key] = tokens[0]
    require(('RESTIC_REPOSITORY' in values) != ('RESTIC_REPOSITORY_FILE' in values), 'One repository source required')
    require('RESTIC_PASSWORD_FILE' in values, 'Use external Restic password file')
    for key in ('RESTIC_PASSWORD_FILE', 'RESTIC_REPOSITORY_FILE'):
        if key in values:
            private_file(values[key])
    # Do not inherit a conflicting repository/password/credential from a shell.
    env = {key: value for key, value in os.environ.items()
           if not key.startswith(('RESTIC_', 'AWS_', 'B2_'))}
    return {**env, **values}


def notify(cfg, code):
    helper = Path(cfg['alert_command'][0])
    info = helper.stat()
    require(info.st_uid == 0 and info.st_mode & 0o022 == 0 and os.access(helper, os.X_OK), 'Trusted alert helper required')
    # Contract: existing adapter accepts ONE non-sensitive event code.
    run([str(helper), code])


def dump(cfg, target):
    option = str(client_option_file(cfg['backup_option_file']))
    databases = list(DATABASES) + cfg['existing_databases']
    client = ['mariadb', '--defaults-file=' + option, '--batch', '--skip-column-names']
    names = ','.join("'" + name + "'" for name in databases)
    found = run(client, data='SELECT SCHEMA_NAME FROM information_schema.SCHEMATA WHERE SCHEMA_NAME IN (' + names + ');')
    require(set(found.splitlines()) == set(databases), 'Missing expected backup database')
    nontransactional = run(client, data="SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA IN ("
                           + names + ") AND TABLE_TYPE='BASE TABLE' AND COALESCE(ENGINE,'')<>'InnoDB';")
    require(nontransactional.strip() == '0', 'Non-InnoDB table requires a separate approved backup method')
    limit = shutil.disk_usage(ROOT).free - cfg['min_free_disk_gib'] * 1024**3
    require(limit > 256 * 1024**2, 'Insufficient private dump headroom')
    command = ['mariadb-dump', '--defaults-file=' + option, '--single-transaction', '--quick',
               '--routines', '--events', '--triggers', '--hex-blob', '--default-character-set=utf8mb4',
               '--skip-add-drop-table', '--databases', *databases]
    fd = os.open(target, os.O_WRONLY | os.O_CREAT | os.O_EXCL | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, 'wb') as stream:
        process = subprocess.Popen(command, stdout=subprocess.PIPE, stderr=subprocess.DEVNULL)
        try:
            copied = 0
            while True:
                chunk = process.stdout.read(65536)
                if not chunk:
                    break
                copied += len(chunk)
                require(copied <= limit, 'Dump exceeded reserved disk budget')
                stream.write(chunk)
            require(process.wait() == 0, 'Dump failed; no success snapshot may be claimed')
            stream.flush()
            os.fsync(stream.fileno())
        finally:
            if process.poll() is None:
                process.kill()
                process.wait()
            process.stdout.close()
    require(Path(target).stat().st_size > 0, 'Empty dump rejected')
    with Path(target).open('rb') as stream:
        stream.seek(max(0, Path(target).stat().st_size - 2048))
        require(b'-- Dump completed on' in stream.read(2048), 'Dump completion marker missing')


def backup(cfg, env):
    work = ROOT / ('run-' + datetime.now(timezone.utc).strftime('%Y%m%dT%H%M%S%fZ'))
    work.mkdir(mode=0o700)
    partial = work / 'databases.partial'
    dump(cfg, partial)
    complete = work / 'databases.dump'
    partial.rename(complete)
    # One invocation / snapshot: all selected databases share a consistent snapshot.
    # Files/media are online, NOT claimed atomic with the database snapshot.
    for path in PATHS:
        require(Path(path).is_dir(), 'Expected backup path missing')
    run(['restic', 'backup', '--host', cfg['expected_host'], '--tag', 'mrhba-infra-v2', '--json',
         '--exclude', '/srv/mrhba/shared/wordpress/cache',
         '--exclude', '/srv/mrhba/shared/ops/var/cache',
         '--exclude', '/srv/mrhba/shared/api/var/cache',
         *PATHS, str(work)], env=env)
    # Keep the local dump until an operator confirms restore evidence and retention.
    # No automated plaintext-dump deletion is introduced in this extension.
    notify(cfg, 'MRHBA_INFRA_V2_BACKUP_SUCCEEDED')


def health(cfg, env):
    require(shutil.disk_usage('/srv/mrhba').free >= cfg['min_free_disk_gib'] * 1024**3, 'Disk headroom low')
    require(run(['getenforce']).strip() == 'Enforcing', 'SELinux no longer Enforcing')
    snapshots = json.loads(run(['restic', 'snapshots', '--host', cfg['expected_host'], '--tag', 'mrhba-infra-v2', '--json'], env=env))
    require(snapshots, 'No extension backup snapshot')
    latest = max(datetime.fromisoformat(row['time'].replace('Z', '+00:00')) for row in snapshots)
    age = (datetime.now(timezone.utc) - latest).total_seconds()
    require(0 <= age <= 30 * 3600, 'Extension backup stale')
    notify(cfg, 'MRHBA_INFRA_V2_HEALTH_SUCCEEDED')


def restore(args, cfg, env):
    require(args.snapshot and re.fullmatch(r'[0-9a-f]{64}', args.snapshot), 'Explicit immutable snapshot ID required')
    require(args.output and re.fullmatch(r'/srv/mrhba/shared/restore-tests/infra-v2-[A-Za-z0-9_-]+', args.output),
            'Restore only into a new private drill directory')
    target = no_symlinks(args.output)
    require(not target.exists(), 'Restore target must not exist')
    parent = no_symlinks(target.parent)
    require(parent.is_dir() and parent.stat().st_uid == 0 and parent.stat().st_mode & 0o077 == 0,
            'Private restore parent required')
    target.mkdir(mode=0o700)
    run(['restic', 'restore', args.snapshot, '--verify', '--target', str(target)], env=env)
    # Never import a dump into the running VPS DB. Drill import is isolated/manual.
    notify(cfg, 'MRHBA_INFRA_V2_FILES_RESTORED_VERIFY_DB_SEPARATELY')


def execute(args, cfg):
    lock_path = no_symlinks(ROOT / 'backup.lock')
    fd = os.open(lock_path, os.O_WRONLY | os.O_CREAT | os.O_NOFOLLOW, 0o600)
    with os.fdopen(fd, 'w') as lock:
        fcntl.flock(lock.fileno(), fcntl.LOCK_EX | fcntl.LOCK_NB)
        try:
            env = restic_env(cfg)
            if args.operation == 'backup':
                backup(cfg, env)
            elif args.operation == 'health':
                health(cfg, env)
            else:
                restore(args, cfg, env)
        except Exception:
            notify(cfg, 'MRHBA_INFRA_V2_' + args.operation.upper() + '_FAILED')
            raise
