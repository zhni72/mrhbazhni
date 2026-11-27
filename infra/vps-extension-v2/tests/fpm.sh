#!/usr/bin/env sh
set -eu
# Container-only users; no host account or application is touched.
addgroup -S mrhba-wp
adduser -S -D -H -G mrhba-wp mrhba-wp
addgroup -S nginx
adduser -S -D -H -G nginx nginx
mkdir -p /etc/mrhba/infra-extension-v2/active /run/mrhba-wp-fpm /srv/mrhba/shared/wordpress/logs /srv/mrhba/shared/wordpress/private /srv/mrhba/shared/wordpress/sessions
cp /bundle/templates/php/wordpress-pool.conf.in /etc/mrhba/infra-extension-v2/active/wordpress-pool.conf
cp /bundle/templates/php/wordpress-fpm.conf.in /etc/mrhba/infra-extension-v2/active/wordpress-fpm.conf
php-fpm -tt --fpm-config /etc/mrhba/infra-extension-v2/active/wordpress-fpm.conf
printf '%s\n' 'FPM_ISOLATED_CONFIG=PASS'
