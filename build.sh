#!/bin/bash
# Builds releases/abdashboard.txz from source/ for the Appdata Backup Dashboard
# plugin. Nothing is downloaded: the package is just the files under source/.
#
#   bash build.sh [version]
set -euo pipefail
cd "$(dirname "$0")"
VERSION="${1:-$(date +%Y.%m.%d)}"
OUTPUT="releases/abdashboard.txz"
echo "==> Appdata Backup Dashboard build (version: $VERSION)"
mkdir -p releases
rm -f "$OUTPUT"
# Deterministic-ish archive: root ownership, sorted names, fixed mtimes.
tar --owner=root --group=root --numeric-owner --sort=name \
    --mtime="@${SOURCE_DATE_EPOCH:-0}" -C source -cJf "$OUTPUT" usr/local/emhttp/plugins/AppdataBackupDashboard
MD5=$(md5sum "$OUTPUT" | awk '{print $1}')
echo "--> $OUTPUT  md5 $MD5"
