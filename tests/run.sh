#!/bin/bash
# Runs every *_test.php. Core PHP only.
cd "$(dirname "$0")" || exit 2
fail=0
for t in *_test.php; do
  echo "== $t"
  php "$t" || fail=1
done
exit $fail
