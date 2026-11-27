"""One consolidated local recipe. Docker resources are owned, temporary and offline."""
from datetime import datetime, timezone
import hashlib
import json
from pathlib import Path
import re
import subprocess
import sys
import uuid
sys.dont_write_bytecode = True

ROOT = Path(__file__).resolve().parents[1]
IMAGES = {
    'python': 'python:3.13-slim@sha256:e48f59cdba69a3cbd9ed2cf0f348d90d45a8d350d98134cf1070bc106ee9ed90',
    'nginx': 'nginx:stable-alpine@sha256:8eb04fe3b385090e9aa02961f77398ad09b6bf33ab07f6669a5bb7acce22c0d3',
    'fpm': 'php:8.3-fpm-alpine@sha256:1180fcd9c96923142c08b3bb6b7fac865dbf3c802fc9f42982e5323aedee97a8',
    'mariadb': 'mariadb:11.8@sha256:e1d5495f445654134f226f55a41ce0da227116f6f27f283101f405c794d841fc',
}


def docker(args):
    result = subprocess.run(['docker', *args], text=True, capture_output=True)
    output = result.stdout + result.stderr
    if result.returncode:
        raise RuntimeError(output)
    return output


def manifest():
    return {str(path.relative_to(ROOT)).replace('\\', '/'): hashlib.sha256(path.read_bytes()).hexdigest()
            for path in sorted(ROOT.rglob('*')) if path.is_file()
            and path.name not in ('QUALIFICATION_LOCAL.json', 'SHA256SUMS')
            and '__pycache__' not in path.parts}


def main():
    if sys.flags.optimize:
        raise RuntimeError('QA must not disable assertions')
    before = manifest()
    label = 'mrhbazhni.infra-v2-qa=' + uuid.uuid4().hex
    volume = 'mrhba-infra-v2-cert-' + uuid.uuid4().hex
    created = False
    result = {'scope': 'NEW_EXTENSION_ONLY', 'images': IMAGES, 'checks': {}, 'vps_accessed': False,
              'production_modified': False, 'final_vps_status': 'NOT_EXECUTED'}
    common = ['run', '--rm', '--pull', 'never', '--network', 'none', '--label', label,
              '--mount', 'type=bind,source=' + str(ROOT) + ',target=/bundle,readonly', '--workdir', '/bundle']
    try:
        output = docker(common + ['--read-only', '--tmpfs', '/tmp:rw,size=128m', IMAGES['python'],
                                'python', '-B', '-m', 'unittest', 'discover', '-s', 'tests', '-v'])
        print(output)
        tests = re.search(r'Ran (\d+) tests', output)
        if not tests or '\nOK' not in output:
            raise RuntimeError('Missing unit result')
        result['checks']['unit_tests'] = int(tests[1])
        from real_sql import qualify as sql_qualify
        result['checks']['mariadb_118'] = sql_qualify(IMAGES['mariadb'], label)
        print('MARIADB_118_NEW_PRINCIPAL_CHECKS=PASS')
        docker(common + ['--read-only', IMAGES['python'], 'bash', '-c',
                         'for file in bin/*.sh tests/*.sh; do bash -n "$file" || exit; done'])
        result['checks']['shell_syntax'] = 'PASS'
        docker(['volume', 'create', '--label', label, volume])
        created = True
        generate = '$k=openssl_pkey_new(["private_key_bits"=>2048]);$c=openssl_csr_new(["commonName"=>"mrhbazhni.com"],$k);$x=openssl_csr_sign($c,null,$k,1);openssl_pkey_export_to_file($k,"/certs/privkey.pem");openssl_x509_export_to_file($x,"/certs/fullchain.pem");chmod("/certs/privkey.pem",0600);'
        docker(common + ['--read-only', '--mount', 'type=volume,source=' + volume + ',target=/certs',
                         '--entrypoint', 'php', IMAGES['fpm'], '-r', generate])
        print(docker(common + ['--mount', 'type=volume,source=' + volume + ',target=/etc/letsencrypt/live/mrhbazhni.com,readonly',
                              '--entrypoint', '/bin/sh', IMAGES['nginx'], 'tests/nginx.sh']))
        result['checks']['nginx_syntax'] = 'PASS'
        result['checks']['nginx_http_guards'] = '7/7_PASS'
        print(docker(common + ['--entrypoint', '/bin/sh', IMAGES['fpm'], 'tests/fpm.sh']))
        result['checks']['fpm_syntax'] = 'PASS'
        for name in before:
            data = (ROOT / name).read_text()
            if re.search(r'-----BEGIN (?:RSA |EC |OPENSSH )?PRIVATE KEY-----', data):
                raise RuntimeError('Private key in bundle')
            if re.search(r'(?:mysql|mariadb)://[^\s/:]+:[^\s@]+@', data):
                raise RuntimeError('Password DSN in bundle')
            if re.search(r'^\s*(?:APP_SECRET|DB_PASSWORD|RESTIC_PASSWORD|MRHBA_API_TOKEN)\s*=\s*[A-Za-z0-9+/=_-]{16,}', data, re.M):
                raise RuntimeError('Literal secret assignment in bundle')
        result['checks']['secret_scan'] = 'PASS_NO_DETECTED_SECRET'
        if manifest() != before:
            raise RuntimeError('Source mutated during QA')
        result['checks']['source_unchanged_during_qa'] = True
        result['local_recipe'] = 'PASS'
    except Exception as error:
        result['local_recipe'] = 'FAIL'
        result['error'] = str(error)
        print(str(error), file=sys.stderr)
    finally:
        if created:
            docker(['volume', 'rm', volume])
        remaining = {
            'containers': docker(['ps', '-a', '--filter', 'label=' + label, '--format', '{{.ID}}']).strip(),
            'volumes': docker(['volume', 'ls', '--filter', 'label=' + label, '--format', '{{.Name}}']).strip(),
        }
        result['qa_resources_remaining'] = {key: 0 if not value else len(value.splitlines()) for key, value in remaining.items()}
        if any(result['qa_resources_remaining'].values()):
            result['local_recipe'] = 'FAIL'
        result['timestamp_utc'] = datetime.now(timezone.utc).isoformat()
        with (ROOT / 'docs/QUALIFICATION_LOCAL.json').open('w', encoding='utf-8', newline='\n') as stream:
            stream.write(json.dumps(result, indent=2) + '\n')
    return 0 if result['local_recipe'] == 'PASS' else 1


if __name__ == '__main__':
    sys.exit(main())
