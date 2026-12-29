#!/usr/bin/env bash
# "make loadtest": switch to the load test stack, prepare known data, run the
# rush while sampling the database, CPU and memory, check the counter, and put the
# normal stack back, also when something fails.
# Everything a run produces goes to loadtest/out/<run>/.
set -euo pipefail
cd "$(dirname "$0")/.."

export RUNNERS="${RUNNERS:-5000}" SPOTS="${SPOTS:-500}" ARRIVAL_SECONDS="${ARRIVAL_SECONDS:-60}"
# PHP-FPM workers and max_connections for this run; compose.loadtest.yaml and
# fpm-loadtest.conf read them, and they are checked below. The normal stack has
# 20 and 100.
export LOADTEST_WORKERS="${WORKERS:-60}" LOADTEST_MAX_CONNECTIONS="${MAX_CONNECTIONS:-150}"

OUT="loadtest/out/$(date +%Y%m%d-%H%M%S)-runners$RUNNERS-seconds$ARRIVAL_SECONDS-workers$LOADTEST_WORKERS"
mkdir -p "$OUT"

compose() { docker compose -f compose.yaml -f compose.loadtest.yaml "$@"; }
sql() { compose exec -T db psql -U app -d app_loadtest -Atq -v ON_ERROR_STOP=1 -c "$1"; }
console() { compose exec -T app php bin/console "$@"; }

sampler=''
resource_sampler=''
SAMPLER_CONTAINER=start-line-loadtest-sampler
restore() {
  status=$?
  trap - EXIT
  if [ -n "$resource_sampler" ]; then docker rm -f "$SAMPLER_CONTAINER" > /dev/null 2>&1 || true; fi
  if [ -n "$sampler" ]; then bash loadtest/lock-waits.sh stop || true; fi
  echo "--- Restoring the normal stack"
  if ! docker compose up -d --wait; then
    echo "Could not restore the normal stack. Run: make up" >&2
    status=1
  fi
  exit "$status"
}
trap restore EXIT

echo "--- Switching to the load test stack"
compose stop worker
compose up -d --wait db
# Debug is off, so Symfony never notices changed code: rebuild the cache first.
compose run --rm --no-deps app php bin/console cache:clear
compose run --rm app php bin/console doctrine:database:create --if-not-exists
compose run --rm app php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
compose up -d --wait db app nginx worker
sql 'CREATE EXTENSION IF NOT EXISTS pg_stat_statements'

echo "--- Preparing the data"
console app:loadtest:prepare --runners="$RUNNERS" --spots="$SPOTS" | tee "$OUT/prepare.txt"

echo "--- Checking what is really running"
workers=$(compose exec -T app sh -c 'for f in /proc/[0-9]*/cmdline; do tr "\0" " " < "$f"; echo; done 2> /dev/null' | grep -c '^php-fpm: pool www' || true)
max_connections=$(sql 'SHOW max_connections')
{
  echo "PHP-FPM workers: $workers"
  echo "max_connections: $max_connections"
  console about | grep -E '^ +(Environment|Debug) '
  echo "app database:    $(console dbal:run-sql 'SELECT current_database() AS db' | grep _ | tr -d ' ')"
  echo "worker database: $(compose exec -T worker php bin/console dbal:run-sql 'SELECT current_database() AS db' | grep _ | tr -d ' ')"
} | tee "$OUT/settings.txt"
if [ "$workers" != "$LOADTEST_WORKERS" ] || [ "$max_connections" != "$LOADTEST_MAX_CONNECTIONS" ]; then
  echo "Expected $LOADTEST_WORKERS workers and max_connections=$LOADTEST_MAX_CONNECTIONS." >&2
  exit 1
fi

sql 'SELECT pg_stat_statements_reset()' > /dev/null
# PHP opens new database connections on every request; this counts them.
sessions_query='SELECT sessions
                  FROM pg_stat_database
                 WHERE datname = current_database()'
sessions_before=$(sql "$sessions_query")
bash loadtest/lock-waits.sh > "$OUT/lock-waits.txt" 2> "$OUT/lock-waits.err" &
sampler=$!
until [ -s "$OUT/lock-waits.txt" ]; do
  kill -0 "$sampler" || { echo "The lock sampler did not start." >&2; exit 1; }
  sleep 0.2
done
# CPU and memory, read from the cgroup files by a container that sees them all.
containers=()
for service in app db nginx worker; do
  containers+=("$service=$(compose ps -q --no-trunc "$service")")
done
docker run --rm -i --name "$SAMPLER_CONTAINER" --cgroupns=host --network none \
  --entrypoint bash postgres:18 -s -- "${containers[@]}" < loadtest/sample.sh > "$OUT/resources.txt" &
resource_sampler=$!
until [ -s "$OUT/resources.txt" ]; do
  kill -0 "$resource_sampler" || { echo "The resource sampler did not start." >&2; exit 1; }
  sleep 0.2
done

echo "--- Rush: $RUNNERS runners in $ARRIVAL_SECONDS s for $SPOTS spots"
started=$(date -u +%Y-%m-%dT%H:%M:%SZ)
k6_status=0
compose run --rm -e RUNNERS -e SPOTS -e ARRIVAL_SECONDS k6 run --quiet \
  --summary-trend-stats='avg,med,p(90),p(95),p(99),max' /loadtest/rush.js 2>&1 | tee "$OUT/k6.txt" || k6_status=$?

# A sampler that died during the rush would give a peak that is too low.
sampler_alive=yes
kill -0 "$sampler" 2> /dev/null || sampler_alive=no
resource_sampler_alive=yes
kill -0 "$resource_sampler" 2> /dev/null || resource_sampler_alive=no
docker rm -f "$SAMPLER_CONTAINER" > /dev/null 2>&1 || true
wait "$resource_sampler" 2> /dev/null || true
resource_sampler=''
bash loadtest/lock-waits.sh stop
wait "$sampler" 2> /dev/null || true
sampler=''

echo "--- Results"
sql "SELECT calls, round(total_exec_time) AS total_ms, round(mean_exec_time::numeric, 3) AS mean_ms,
             regexp_replace(query, '\s+', ' ', 'g')
       FROM pg_stat_statements
      WHERE dbid = (SELECT oid FROM pg_database WHERE datname = current_database())
        AND query NOT LIKE '%pg_stat%'
      ORDER BY total_exec_time DESC
      LIMIT 5" | tee "$OUT/top-queries.txt"
# Status codes nginx sent, and its own complaints (such as PHP-FPM not accepting).
compose logs --no-log-prefix --since "$started" nginx > "$OUT/nginx.log" 2>&1
# "|| true": grep fails when nothing matches, which must not end the script here.
{ grep -oE '"(GET|POST) /(events|holds)[^"]*" [0-9]{3}' "$OUT/nginx.log" || true; } | awk '{print $1, $3}' | sed 's#/[0-9]*"##; s/"//g' | sort | uniq -c | tee "$OUT/status-codes.txt"
compose logs --no-log-prefix --since "$started" app > "$OUT/app.log" 2>&1
{
  echo "PHP-FPM workers: $workers"
  echo "max_connections: $max_connections"
  awk -F'|' '$2 ~ /^[0-9]+$/ { n++; if ($2 > locks) locks = $2; if ($3 > conns) conns = $3 }
    END { printf "peak connections: %d\npeak lock waits: %d\nsamples: %d\n", conns, locks, n }' "$OUT/lock-waits.txt"
  echo "sampler running until the end: $sampler_alive"
  echo "resource sampler running until the end: $resource_sampler_alive"
  # Includes the few connections of this script and of the worker.
  echo "database connections opened during the rush: $(($(sql "$sessions_query") - sessions_before))"
  echo "time spent running statements: $(sql "SELECT round(sum(total_exec_time))
      FROM pg_stat_statements
     WHERE dbid = (SELECT oid FROM pg_database WHERE datname = current_database())
       AND query NOT LIKE '%pg_stat%'") ms"
  echo "nginx errors: $(grep -c '\[error\]' "$OUT/nginx.log" || true)"
  echo "app errors: $(grep -cE '"level_name":"(ERROR|CRITICAL)"' "$OUT/app.log" || true)"
  sql "SELECT 'spots_taken=' || (SELECT sum(spots_taken) FROM distances)
              || ' active_holds=' || (SELECT count(*) FROM holds WHERE status = 'active')
              || ' holds=' || (SELECT count(*) FROM holds)
              || ' orders=' || (SELECT count(*) FROM orders)"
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

check_status=0
console app:counter:check | tee "$OUT/counter-check.txt" || check_status=$?
echo "counter check exit code: $check_status, k6 exit code: $k6_status" | tee -a "$OUT/summary.txt"
echo "Results are in $OUT"

[ "$k6_status" = 0 ] && [ "$check_status" = 0 ] && [ "$sampler_alive" = yes ] && [ "$resource_sampler_alive" = yes ]
