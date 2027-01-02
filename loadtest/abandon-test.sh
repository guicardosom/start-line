#!/usr/bin/env bash
# "make abandontest" (AT-3): every spot is held, some holders never pay, and other runners
# must be able to take exactly those spots within 30 seconds of the holds expiring (NFR-7).
#
# A hold lasts 10 minutes. Rather than wait, the script moves the expiry of the abandoned
# holds to a few seconds ahead. The worker still has to expire them on its own.
# Everything a run produces goes to loadtest/out/<run>-abandon/.
set -euo pipefail
cd "$(dirname "$0")/.."

export SPOTS="${SPOTS:-500}" ABANDONERS="${ABANDONERS:-200}"
# Twice the spots: the first half hold them, the second half want what is abandoned.
export RUNNERS=$((SPOTS * 2))
# How far ahead the abandoned holds are set to expire: long enough for k6 to start and for
# the waiting runners to be told "sold out".
EXPIRE_IN_SECONDS=30
# NFR-7.
LIMIT_SECONDS=30
export TAKE_SECONDS=$((EXPIRE_IN_SECONDS + LIMIT_SECONDS + 15))
# The normal stack's values.
WORKERS="${WORKERS:-20}" MAX_CONNECTIONS="${MAX_CONNECTIONS:-100}"
source loadtest/common.sh

OUT="loadtest/out/$(date +%Y%m%d-%H%M%S)-abandon"
mkdir -p "$OUT"

restore() {
  status=$?
  trap - EXIT
  restore_normal_stack || status=1
  exit "$status"
}
trap restore EXIT

switch_to_loadtest_stack
prepare_data
check_settings

failures=0
# Prints one line, and counts a failure if the two values differ.
expect() {
  if [ "$2" = "$3" ]; then
    echo "ok      $1: $2"
  else
    echo "FAILED  $1: $2, expected $3"
    failures=$((failures + 1))
  fi
}
# Runs one phase of abandon.js. A failed threshold is counted, and the checks still run.
phase() {
  local code=0
  compose run --rm -e PHASE="$1" -e SPOTS -e ABANDONERS -e TAKE_SECONDS k6 run --quiet /loadtest/abandon.js \
    > "$OUT/k6-$1.txt" 2>&1 || code=$?
  grep -E '^ +(holds_created|payments_confirmed|sold_out|http_req_failed)\.' "$OUT/k6-$1.txt" || true
  expect "k6 exit code, phase $1" "$code" 0
}

echo "--- $SPOTS runners take every spot; $ABANDONERS of them never pay"
phase hold
expect 'confirmed registrations' "$(count_rows registrations confirmed)" $((SPOTS - ABANDONERS))
expect 'holds still active' "$(count_rows holds active)" "$ABANDONERS"

last_id=$(sql 'SELECT max(id) FROM holds')
deadline=$(sql "SELECT now() + interval '$EXPIRE_IN_SECONDS seconds';")
sql "UPDATE holds
  SET expires_at = '$deadline'
  WHERE status = 'active';" > /dev/null

echo "--- The abandoned holds expire in $EXPIRE_IN_SECONDS s; $SPOTS other runners keep asking"
phase take

echo "--- Results"
expect 'abandoned holds expired' "$(count_rows holds expired)" "$ABANDONERS"
expect 'spots taken by other runners' "$(sql "SELECT count(*) FROM holds WHERE id > $last_id;")" "$ABANDONERS"
# A hold lasts 10 minutes, so it was created that long before it expires.
taken="SELECT
    %s(expires_at - interval '10 minutes' - '$deadline'::timestamptz)
FROM holds
WHERE id > $last_id"
expect 'spots taken before the holds expired' \
  "$(sql "SELECT count(*) FROM holds WHERE id > $last_id AND expires_at - interval '10 minutes' < '$deadline';")" 0
# shellcheck disable=SC2059 # $taken is the format on purpose.
sql "SELECT
    'seconds from expiry until a spot was taken again: first ' || coalesce(round(extract(epoch FROM ($(printf "$taken" min))), 1)::text, '-')
    || ', last ' || coalesce(round(extract(epoch FROM ($(printf "$taken" max))), 1)::text, '-');" | tee "$OUT/times.txt"
expect "spots taken again more than $LIMIT_SECONDS s after expiry" \
  "$(sql "SELECT count(*) FROM holds WHERE id > $last_id AND expires_at - interval '10 minutes' > '$deadline'::timestamptz + interval '$LIMIT_SECONDS seconds';")" 0
expect 'spots_taken' "$(sql 'SELECT sum(spots_taken) FROM distances')" "$SPOTS"
code=0
console app:counter:check > "$OUT/counter-check.txt" || code=$?
expect 'exit code of app:counter:check' "$code" 0
code=0
console app:payments:check > "$OUT/payments-check.txt" || code=$?
expect 'exit code of app:payments:check' "$code" 0

echo "Results are in $OUT"
if [ "$failures" -gt 0 ]; then
  echo "FAIL: $failures checks failed"
  exit 1
fi
echo "PASS"
