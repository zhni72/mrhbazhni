#!/usr/bin/env bash
set -euo pipefail
if [[ "${1:-}" != --apply || "${2:-}" != --authorize-new-path-labels ]]; then
    printf '%s\n' 'DRY_RUN: new WP/CRM path labels only; no policy/boolean change.'
    exit 0
fi
[[ $EUID == 0 && $(hostname -f) == vps.mrhbazhni.com && $(getenforce) == Enforcing ]]
# Refuse an existing conflicting local rule; never replace a baseline rule.
ensure() {
    local pattern=$1 type=$2 current
    current=$(semanage fcontext -l -C | awk -v p="$pattern" '$1==p {print $NF}')
    if [[ -n "$current" ]]; then
        [[ "$current" == *":$type:"* ]]
    else
        semanage fcontext -a -t "$type" "$pattern"
    fi
}
ensure '/srv/mrhba/apps/wordpress(/.*)?' httpd_sys_content_t
ensure '/srv/mrhba/releases/wordpress(/.*)?' httpd_sys_content_t
ensure '/srv/mrhba/shared/wordpress(/.*)?' httpd_sys_content_t
ensure '/srv/mrhba/shared/wordpress/uploads(/.*)?' httpd_sys_rw_content_t
ensure '/srv/mrhba/shared/wordpress/cache(/.*)?' httpd_sys_rw_content_t
ensure '/srv/mrhba/shared/wordpress/private(/.*)?' httpd_sys_rw_content_t
ensure '/srv/mrhba/shared/wordpress/logs(/.*)?' httpd_log_t
ensure '/srv/mrhba/shared/logs/wordpress(/.*)?' httpd_log_t
ensure '/srv/mrhba/shared/wordpress/sessions(/.*)?' httpd_var_run_t
ensure '/etc/mrhba/wordpress(/.*)?' httpd_config_t
ensure '/etc/mrhba/crm(/.*)?' httpd_config_t
ensure '/run/mrhba-wp-fpm(/.*)?' httpd_var_run_t
restorecon -R /srv/mrhba/apps/wordpress /srv/mrhba/releases/wordpress /srv/mrhba/shared/wordpress /srv/mrhba/shared/logs/wordpress /etc/mrhba/wordpress /etc/mrhba/crm
# No setenforce, no permissive domains, no generated audit2allow, no global boolean.
