#!/bin/bash
# Checks one Appdata Backup set against its own checksums.sha256 (read-only).
# Writes progress and the result to /tmp/abdashboard/verify-<set>.json only.
#
#   verify_set.sh /mnt/user/backups/unraid_backups/ab_20261214_010001
set -u
SET_DIR="${1%/}"
NAME=$(basename "$SET_DIR")
OUT_DIR=/tmp/abdashboard
OUT="$OUT_DIR/verify-$NAME.json"
mkdir -p "$OUT_DIR"
[[ "$NAME" =~ ^ab_[0-9]{8}_[0-9]{6}(-failed)?$ ]] || exit 2
[ -f "$SET_DIR/checksums.sha256" ] || exit 2
if [ -f "$OUT" ] && grep -q '"state":"running"' "$OUT"; then
  PID=$(sed -n 's/.*"pid":\([0-9]*\).*/\1/p' "$OUT")
  [ -n "$PID" ] && kill -0 "$PID" 2>/dev/null && exit 0
fi
START=$(date +%s)
TOTAL=$(grep -c . "$SET_DIR/checksums.sha256")
printf '{"set":"%s","state":"running","started":%s,"total":%s,"pid":%s}\n' "$NAME" "$START" "$TOTAL" "$$" > "$OUT"
LOG=$(mktemp)
( cd "$SET_DIR" && nice -n 19 ionice -c 3 sha256sum -c checksums.sha256 > "$LOG" 2>/dev/null )
END=$(date +%s)
php -r '
  [$_, $log, $set, $start, $end, $total] = $argv;
  $bad = [];
  foreach (file($log, FILE_IGNORE_NEW_LINES) ?: [] as $l) {
    if (preg_match("/^(.*): (FAILED.*)$/", $l, $m)) $bad[] = $m[1];
  }
  echo json_encode(["set" => $set, "state" => "done", "started" => (int) $start, "finished" => (int) $end,
    "took" => $end - $start, "total" => (int) $total, "bad" => count($bad), "bad_files" => array_slice($bad, 0, 50)]);
' "$LOG" "$NAME" "$START" "$END" "$TOTAL" > "$OUT.tmp" && mv -f "$OUT.tmp" "$OUT"
rm -f "$LOG"
