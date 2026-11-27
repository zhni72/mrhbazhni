#!/usr/bin/env bash
set -euo pipefail
if [[ "${1:-}" != --apply || "${2:-}" != --authorize-install-tooling ]]; then
    printf '%s\n' 'DRY_RUN: install only inactive extension tooling; no service enable/start.'
    exit 0
fi
[[ $EUID == 0 && $(hostname -f) == vps.mrhbazhni.com ]]
source_dir=$(cd -- "$(dirname -- "${BASH_SOURCE[0]}")/.." && pwd -P)
destination=/usr/local/lib/mrhba/infra-extension-v2
cd "$source_dir"
sha256sum --strict -c SHA256SUMS
# Installation is create-only; a different existing version needs a reviewed upgrade.
python3 - "$source_dir" "$destination" <<'PY'
import os
from pathlib import Path
import sys
source, target = map(Path, sys.argv[1:])
sys.path.insert(0, str(source / 'lib'))
from extension import no_symlinks, require, write_once
for directory in (target.parent, target):
    no_symlinks(directory)
    if directory.exists():
        require(directory.is_dir() and directory.stat().st_uid == 0 and directory.stat().st_mode & 0o022 == 0,
                'Unsafe installation directory')
    else:
        directory.mkdir(mode=0o755)
for name in ('lib', 'templates', 'bin'):
    for file in sorted((source / name).rglob('*')):
        require(not file.is_symlink(), 'Symlink in bundle')
        if file.is_file():
            dest = no_symlinks(target / file.relative_to(source))
            dest.parent.mkdir(parents=True, exist_ok=True, mode=0o755)
            write_once(dest, file.read_bytes(), 0o644)
print('INACTIVE_TOOLING_INSTALLED; NO_SERVICE_ACTIVATED')
PY
