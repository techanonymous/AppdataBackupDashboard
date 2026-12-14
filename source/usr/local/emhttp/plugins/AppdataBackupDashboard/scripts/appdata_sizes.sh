#!/bin/bash
# Measures appdata folder sizes for the Appdata Backup Dashboard (read-only).
# Runs in the background at idle CPU and I/O priority, at most every few hours,
# because a du over hundreds of GB of appdata is too slow for a page load.
# Writes only /tmp/abdashboard/sizes.json.
#
#   appdata_sizes.sh /mnt/nvme/appdata [/mnt/other/source ...]
set -u
OUT_DIR=/tmp/abdashboard
OUT="$OUT_DIR/sizes.json"
LOCK="$OUT_DIR/sizes.running"
mkdir -p "$OUT_DIR"
[ -e "$LOCK" ] && [ $(( $(date +%s) - $(stat -c %Y "$LOCK") )) -lt 7200 ] && exit 0
touch "$LOCK"
trap 'rm -f "$LOCK"' EXIT
TMP="$OUT.tmp.$$"
START=$(date +%s)
{
  for SRC in "$@"; do
    [ -d "$SRC" ] || continue
    # Depth 2: top-level folders plus one level down, enough to size the
    # sub-folders individual containers mount (e.g. immich/postgres).
    nice -n 19 ionice -c 3 du -k -d 2 -- "$SRC" 2>/dev/null
  done
} | php -r '
  $f = [];
  while (($l = fgets(STDIN)) !== false) {
    $p = explode("\t", rtrim($l, "\n"), 2);
    if (count($p) === 2) $f[$p[1]] = (float) $p[0] * 1024;
  }
  echo json_encode(["generated" => time(), "took" => time() - (int) $argv[1], "folders" => $f], JSON_UNESCAPED_SLASHES);
' "$START" > "$TMP" && mv -f "$TMP" "$OUT"
rm -f "$TMP"
