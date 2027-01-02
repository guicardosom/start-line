#!/usr/bin/env bash
# "make crashtest" (AT-5): kills the app and both workers in the middle of a rush in which
# runners pay, starts them again, and checks that no payment was lost (NFR-3, NFR-8).
# Requests that fail while the app is down are expected, so k6's thresholds don't count.
# Everything a run produces goes to loadtest/out/<run>-crash/.
set -euo pipefail
cd "$(dirname "$0")/.."

export RUNNERS="${RUNNERS:-5000}" SPOTS="${SPOTS:-500}" ARRIVAL_SECONDS="${ARRIVAL_SECONDS:-60}"
# A third of the payments are answered at once, a third after 2 seconds, and a third are
# charged but get an error for an answer, so only the external worker can finish them.
export PAY=1 TOKEN="${TOKEN:-tok_ok,tok_slow,tok_lost}" THINK_SECONDS="${THINK_SECONDS:-30}"
CRASH_AFTER_SECONDS="${CRASH_AFTER_SECONDS:-10}"
# The normal stack's values.
WORKERS="${WORKERS:-20}" MAX_CONNECTIONS="${MAX_CONNECTIONS:-100}"
source loadtest/common.sh

OUT="loadtest/out/$(date +%Y%m%d-%H%M%S)-crash"
mkdir -p "$OUT"

rush=''
K6_CONTAINER=start-line-crashtest-k6
restore() {
  status=$?
  trap - EXIT
  if [ -n "$rush" ]; then docker rm -f "$K6_CONTAINER" > /dev/null 2>&1 || true; fi
  restore_normal_stack || status=1
  exit "$status"
}
trap restore EXIT

switch_to_loadtest_stack
prepare_data
check_settings

echo "--- Rush: $RUNNERS runners in $ARRIVAL_SECONDS s for $SPOTS spots, TOKEN=$TOKEN THINK_SECONDS=$THINK_SECONDS"
started=$(date -u +%Y-%m-%dT%H:%M:%SZ)
compose run --rm --name "$K6_CONTAINER" -e RUNNERS -e SPOTS -e ARRIVAL_SECONDS -e PAY -e TOKEN -e THINK_SECONDS \
  k6 run --quiet /loadtest/rush.js > "$OUT/k6.txt" 2>&1 &
rush=$!
# k6 first creates a virtual user for each runner. rush.js logs when the rush itself starts.
until grep -q rush-start "$OUT/k6.txt"; do
  kill -0 "$rush" 2> /dev/null || { echo "k6 did not start; see $OUT/k6.txt" >&2; exit 1; }
  sleep 0.2
done
sleep "$CRASH_AFTER_SECONDS"

echo "--- Crash: killing the app and both workers"
# SIGKILL can't be caught, so nothing gets to finish what it was doing. Docker doesn't
# restart a container that was killed this way, whatever its restart policy.
compose kill --signal SIGKILL app worker worker-external
# Nothing that could change these numbers is running now.
pending_at_crash=$(count_rows payments pending)
saved_at_crash=$(sql 'SELECT count(*) FROM payments')
{
  echo "pending at the crash (payments refunds emails): $(pending_work)"
  echo "payments saved at the crash: $saved_at_crash"
  echo "charged at the stand-in, but not yet paid in the database: $(($(stand_in_total charges) - $(count_rows payments paid)))"
} | tee "$OUT/crash.txt"

compose up -d --wait app worker worker-external
# nginx looks up the app's address only when it starts, and a container that starts again can
# get another one. Whether the site would recover without this is not tested.
compose restart nginx
echo "--- Started again; waiting for the rush to end"

k6_status=0
wait "$rush" || k6_status=$?
rush=''
# k6 exits with 99 if a threshold failed. Anything else means the rush itself went wrong.
if [ "$k6_status" != 0 ] && [ "$k6_status" != 99 ]; then
  echo "k6 failed with exit code $k6_status; see $OUT/k6.txt" >&2
  exit 1
fi
grep -E '^ +(holds_created|payments_confirmed|payments_pending|http_req_failed|iterations|dropped_iterations)\.' "$OUT/k6.txt" || true

echo "--- Results"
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
# The exit code of a check command, whose own output goes to a file.
exit_code_of() {
  local code=0
  console "$1" > "$OUT/${1//:/-}.txt" || code=$?
  echo "$code"
}

waited=0
wait_for_pending_work | tee "$OUT/wait.txt" || waited=$?
expect 'work still pending (1 = yes)' "$waited" 0
expect 'exit code of app:counter:check' "$(exit_code_of app:counter:check)" 0
expect 'exit code of app:payments:check' "$(exit_code_of app:payments:check)" 0
expect 'charges at the stand-in, compared with paid payments' "$(stand_in_total charges)" "$(count_rows payments paid)"
expect 'refunds at the stand-in, compared with sent refunds' "$(stand_in_total refunds)" "$(count_rows refunds sent)"
# Counts the rows themselves: a constraint already keeps spots_taken within the capacity.
expect 'distances over capacity' "$(sql "SELECT
    count(*)
FROM distances AS d
WHERE d.capacity < (SELECT count(*) FROM holds AS h WHERE h.distance_id = d.id AND h.status = 'active')
    + (SELECT count(*) FROM registrations AS r WHERE r.distance_id = d.id AND r.status = 'confirmed');")" 0
# Without these two, a crash that interrupted nothing, or a site that never came back, would
# pass: the checks above find nothing wrong when nothing happened.
expect_above_zero() {
  if [ "$2" -gt 0 ]; then
    echo "ok      $1: $2"
  else
    echo "FAILED  $1: $2, expected more than 0"
    failures=$((failures + 1))
  fi
}
expect_above_zero 'payments pending at the crash' "$pending_at_crash"
expect_above_zero 'payments saved after the restart' "$(($(sql 'SELECT count(*) FROM payments') - saved_at_crash))"
sql "SELECT
    'payments: ' || (SELECT string_agg(status || '=' || n, ' ' ORDER BY status) FROM (SELECT status, count(*) AS n FROM payments GROUP BY status) AS p)
    || ', confirmed registrations: ' || (SELECT count(*) FROM registrations WHERE status = 'confirmed')
    || ', active holds: ' || (SELECT count(*) FROM holds WHERE status = 'active')
    || ', emails sent: ' || (SELECT count(*) FROM outbox_emails WHERE status = 'sent')
    || ', longest until a payment finished: ' || (SELECT round(extract(epoch FROM max(finished_at - created_at)), 1) FROM payments) || ' s';" \
  | tee "$OUT/rows.txt"
compose logs --no-log-prefix --since "$started" app worker worker-external > "$OUT/app.log" 2>&1

echo "Results are in $OUT"
if [ "$failures" -gt 0 ]; then
  echo "FAIL: $failures checks failed"
  exit 1
fi
echo "PASS"
