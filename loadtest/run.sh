#!/usr/bin/env bash
# "make loadtest": switch to the load test stack, prepare known data, run the
# rush while sampling the database, CPU and memory, check the counter and the payments,
# and put the normal stack back, also when something fails.
# Everything a run produces goes to loadtest/out/<run>/.
set -euo pipefail
cd "$(dirname "$0")/.."

export RUNNERS="${RUNNERS:-5000}" SPOTS="${SPOTS:-500}" ARRIVAL_SECONDS="${ARRIVAL_SECONDS:-60}"
# PAY=1: runners who get a spot wait up to THINK_SECONDS and pay with TOKEN, which picks how
# the payment stand-in behaves (stand-ins/payments/index.php).
export PAY="${PAY:-0}" TOKEN="${TOKEN:-tok_ok}" THINK_SECONDS="${THINK_SECONDS:-30}"
source loadtest/common.sh

OUT="loadtest/out/$(date +%Y%m%d-%H%M%S)-runners$RUNNERS-seconds$ARRIVAL_SECONDS-workers$LOADTEST_WORKERS"
if [ "$PAY" = 1 ]; then OUT="$OUT-$TOKEN-think$THINK_SECONDS"; fi
mkdir -p "$OUT"

sampler=''
resource_sampler=''
SAMPLER_CONTAINER=start-line-loadtest-sampler
restore() {
  status=$?
  trap - EXIT
  if [ -n "$resource_sampler" ]; then docker rm -f "$SAMPLER_CONTAINER" > /dev/null 2>&1 || true; fi
  if [ -n "$sampler" ]; then bash loadtest/lock-waits.sh stop || true; fi
  restore_normal_stack || status=1
  exit "$status"
}
trap restore EXIT

# Saves what PostgreSQL logged since the rush began in db.log, and prints how many of those lines
# report a refused connection attempt. The sampler can't see them: they are too short-lived.
count_refused() {
  compose logs --no-log-prefix --since "$started" db > "$OUT/db.log" 2>&1 || return 1
  grep -cE 'too many clients already|remaining connection slots' "$OUT/db.log" || true
}

switch_to_loadtest_stack
prepare_data
check_settings

sql 'SELECT pg_stat_statements_reset()' > /dev/null
# PHP opens new database connections on every request; this counts them.
sessions_query='SELECT
    sessions
FROM pg_stat_database
WHERE datname = current_database();'
sessions_before=$(sql "$sessions_query")
bash loadtest/lock-waits.sh > "$OUT/lock-waits.txt" 2> "$OUT/lock-waits.err" &
sampler=$!
until [ -s "$OUT/lock-waits.txt" ]; do
  kill -0 "$sampler" || { echo "The lock sampler did not start." >&2; exit 1; }
  sleep 0.2
done
# CPU and memory, read from the cgroup files by a container that sees them all.
containers=()
for service in app db nginx worker worker-external payments-loadtest mail-loadtest; do
  containers+=("$service=$(compose ps -q --no-trunc "$service")")
done
docker run --rm -i --name "$SAMPLER_CONTAINER" --cgroupns=host --network none \
  --entrypoint bash postgres:18 -s -- "${containers[@]}" < loadtest/sample.sh > "$OUT/resources.txt" &
resource_sampler=$!
until [ -s "$OUT/resources.txt" ]; do
  kill -0 "$resource_sampler" || { echo "The resource sampler did not start." >&2; exit 1; }
  sleep 0.2
done

echo "--- Rush: $RUNNERS runners in $ARRIVAL_SECONDS s for $SPOTS spots, PAY=$PAY TOKEN=$TOKEN THINK_SECONDS=$THINK_SECONDS"
started=$(date -u +%Y-%m-%dT%H:%M:%SZ)
k6_status=0
compose run --rm -e RUNNERS -e SPOTS -e ARRIVAL_SECONDS -e PAY -e TOKEN -e THINK_SECONDS k6 run --quiet \
  --summary-trend-stats='avg,med,p(90),p(95),p(99),max' /loadtest/rush.js 2>&1 | tee "$OUT/k6.txt" || k6_status=$?

# A sampler that died during the rush would give a peak that is too low.
sampler_alive=yes
kill -0 "$sampler" 2> /dev/null || sampler_alive=no
resource_sampler_alive=yes
kill -0 "$resource_sampler" 2> /dev/null || resource_sampler_alive=no
# Counted here, before anything that needs a new connection: if every connection is still taken,
# "lock-waits.sh stop" below is refused and the script ends.
refused=$(count_refused)
echo "refused connection attempts by the end of the rush: $refused"
docker rm -f "$SAMPLER_CONTAINER" > /dev/null 2>&1 || true
wait "$resource_sampler" 2> /dev/null || true
resource_sampler=''
bash loadtest/lock-waits.sh stop
wait "$sampler" 2> /dev/null || true
sampler=''

echo "--- Results"
sql "SELECT
    calls,
    round(total_exec_time) AS total_ms,
    round(mean_exec_time::numeric, 3) AS mean_ms,
    regexp_replace(query, '\s+', ' ', 'g')
FROM pg_stat_statements
WHERE dbid = (SELECT oid FROM pg_database WHERE datname = current_database())
    AND query NOT LIKE '%pg_stat%'
ORDER BY total_exec_time DESC
LIMIT 5;" | tee "$OUT/top-queries.txt"
# Status codes nginx sent, and its own complaints (such as PHP-FPM not accepting).
compose logs --no-log-prefix --since "$started" nginx > "$OUT/nginx.log" 2>&1
# "|| true": grep fails when nothing matches, which must not end the script here.
{ grep -oE '"(GET|POST) /(events|holds|orders)[^"]*" [0-9]{3}' "$OUT/nginx.log" || true; } | awk '{print $1, $2, $3}' | sed -E 's#/[0-9]+#/{id}#; s/"//g' | sort | uniq -c | tee "$OUT/status-codes.txt"
compose logs --no-log-prefix --since "$started" app > "$OUT/app.log" 2>&1
{
  echo "PHP-FPM workers: $workers"
  echo "PHP-FPM payment workers: $payment_workers"
  echo "max_connections: $max_connections"
  awk -F'|' '$2 ~ /^[0-9]+$/ { n++; if ($2 > locks) locks = $2; if ($3 > conns) conns = $3 }
    END { printf "peak connections: %d\npeak lock waits: %d\nsamples: %d\n", conns, locks, n }' "$OUT/lock-waits.txt"
  echo "sampler running until the end: $sampler_alive"
  echo "resource sampler running until the end: $resource_sampler_alive"
  # Includes the connections of this script and of the two workers.
  echo "database connections opened during the rush: $(($(sql "$sessions_query") - sessions_before))"
  echo "time spent running statements: $(sql "SELECT
      round(sum(total_exec_time))
  FROM pg_stat_statements
  WHERE dbid = (SELECT oid FROM pg_database WHERE datname = current_database())
      AND query NOT LIKE '%pg_stat%';") ms"
  echo "nginx errors: $(grep -c '\[error\]' "$OUT/nginx.log" || true)"
  echo "app errors: $(grep -cE '"level_name":"(ERROR|CRITICAL)"' "$OUT/app.log" || true)"
  sql "SELECT
      'spots_taken=' || (SELECT sum(spots_taken) FROM distances)
      || ' active_holds=' || (SELECT count(*) FROM holds WHERE status = 'active')
      || ' holds=' || (SELECT count(*) FROM holds)
      || ' orders=' || (SELECT count(*) FROM orders);"
} | tee "$OUT/summary.txt"

# rush.js logs when the rush starts and ends, so that CPU is not mixed up with
# k6 creating its virtual users.
rush_start=$(sed -n 's/.*rush-start \([0-9]*\).*/\1/p' "$OUT/k6.txt" | head -1)
rush_end=$(sed -n 's/.*rush-end \([0-9]*\).*/\1/p' "$OUT/k6.txt" | head -1)
{
  awk -v ms="$((rush_end - rush_start))" 'BEGIN { printf "rush: %.1f s\n", ms / 1000 }'
  awk -v start="${rush_start%???}.${rush_start: -3}" -v end="${rush_end%???}.${rush_end: -3}" \
    -f loadtest/sample-summary.awk "$OUT/resources.txt"
  grep -E '^ +(iterations|dropped_iterations|vus|vus_max|http_reqs)\.' "$OUT/k6.txt"
} | tee "$OUT/resources-summary.txt" || true # a k6 that crashed must not skip the counter check

# Returns 1 if a payment is still pending, a spot has no confirmed registration, or the
# stand-in charged more or fewer times than there are paid payments.
check_payments() {
  local failed=0 confirmed charges paid expected=$((RUNNERS < SPOTS ? RUNNERS : SPOTS))
  # k6 only sees the payments answered at once. An unanswered one is settled later.
  wait_for_pending_work || failed=1
  confirmed=$(count_rows registrations confirmed)
  echo "confirmed registrations: $confirmed of $expected"
  [ "$confirmed" = "$expected" ] || failed=1
  # Only the stand-in knows about a second charge for the same spot (NFR-2).
  charges=$(stand_in_total charges)
  paid=$(count_rows payments paid)
  echo "charges at the stand-in: $charges, paid payments: $paid, refunds at the stand-in: $(stand_in_total refunds)"
  [ "$charges" = "$paid" ] || failed=1
  sql "SELECT
      'payments paid=' || count(*) FILTER (WHERE status = 'paid')
      || ' failed=' || count(*) FILTER (WHERE status = 'failed')
      || ', longest until finished: ' || round(extract(epoch FROM max(finished_at - created_at)), 1) || ' s'
  FROM payments;"
  sql "SELECT
      'emails sent=' || count(*) FILTER (WHERE status = 'sent')
      || ' refused=' || count(*) FILTER (WHERE status = 'refused')
      || ', longest until sent: ' || coalesce(round(extract(epoch FROM max(sent_at - created_at)), 1), 0) || ' s'
  FROM outbox_emails;"
  return "$failed"
}

pay_status=0
if [ "$PAY" = 1 ]; then
  echo "--- Payments"
  check_payments | tee "$OUT/payments.txt" || pay_status=1
fi

check_status=0
console app:counter:check | tee "$OUT/counter-check.txt" || check_status=$?
compose logs --no-log-prefix --since "$started" worker worker-external > "$OUT/workers.log" 2>&1
payments_check_status=0
console app:payments:check | tee "$OUT/payments-check.txt" || payments_check_status=$?
# Counted again, for refusals while late payments were settled and checked. A refused check
# doesn't end the script before this: each one above is followed by "||", which also turns
# "set -e" off inside check_payments.
refused=$(count_refused)
echo "refused connection attempts: $refused" | tee -a "$OUT/summary.txt"
echo "counter check exit code: $check_status, payments check exit code: $payments_check_status, k6 exit code: $k6_status" | tee -a "$OUT/summary.txt"
echo "Results are in $OUT"

[ "$k6_status" = 0 ] && [ "$check_status" = 0 ] && [ "$payments_check_status" = 0 ] && [ "$pay_status" = 0 ] && [ "$sampler_alive" = yes ] && [ "$resource_sampler_alive" = yes ] && [ "$refused" = 0 ]
