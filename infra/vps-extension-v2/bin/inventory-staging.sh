#!/usr/bin/env bash
set -euo pipefail
# Names/paths only. No secrets, content reads, removal or service stop.
find /srv/mrhba/apps /srv/mrhba/releases /srv/mrhba/shared -maxdepth 3 -type d -iname '*staging*' -print
systemctl list-unit-files --no-pager '*staging*'
