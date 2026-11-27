#!/usr/bin/env sh
set -eu
active=/etc/mrhba/infra-extension-v2/active
mkdir -p "$active" /srv/mrhba/apps/wordpress/current/wp-content/uploads /srv/mrhba/shared/logs/wordpress
for name in wordpress-locations wordpress-loopback wordpress-https log-format api-loopback; do
    sed -e 's|@@CERT_DIRECTORY@@|/etc/letsencrypt/live/mrhbazhni.com|g' \
        -e 's|@@API_SOCKET@@|/tmp/api-disabled.sock|g' \
        "/bundle/templates/nginx/$name.conf.in" > "$active/$name.conf"
done
printf '%s\n' 'events {}' 'pid /tmp/nginx.pid;' 'error_log stderr;' 'http {' \
    'include /etc/nginx/mime.types;' \
    "include $active/log-format.conf;" \
    "include $active/wordpress-loopback.conf;" \
    "include $active/wordpress-https.conf;" \
    "include $active/api-loopback.conf;" '}' > /tmp/extension-nginx.conf
nginx -t -c /tmp/extension-nginx.conf
printf '%s\n' 'public-static-only' > /srv/mrhba/apps/wordpress/current/probe.txt
printf '%s\n' 'do-not-execute' > /srv/mrhba/apps/wordpress/current/wp-content/uploads/probe.php
printf '%s\n' 'do-not-serve' > /srv/mrhba/apps/wordpress/current/wp-config.php
nginx -c /tmp/extension-nginx.conf
trap 'nginx -s quit -c /tmp/extension-nginx.conf >/dev/null 2>&1 || true' EXIT
check() {
    status=$(wget -S -O /dev/null "http://127.0.0.1:8082$1" 2>&1 | awk '/HTTP\// {print $2; exit}')
    test "$status" = "$2"
}
check /probe.txt 200
check /city-tours-booking/ 403
check /city-tours-booking/api/index.php 403
check /wp-content/uploads/probe.php 403
check /wp-config.php 404
check /.git/config 404
check /backup.sql 404
printf '%s\n' 'NGINX_SYNTAX=PASS' 'NGINX_HTTP_GUARDS=7/7_PASS'
