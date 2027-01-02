# Shared by run.sh and crash-test.sh: switching to the load test stack, and back.
# It is "sourced", which runs it inside the calling script, so these functions and
# the "export" end up there.

# PHP-FPM workers in the "www" pool and max_connections; compose.loadtest.yaml and
# fpm-loadtest.conf read them, and check_settings checks them. The normal stack has 20 and 100.
# The "payments" pool has 30 workers in both (docker/php/fpm-pool.conf).
export LOADTEST_WORKERS="${WORKERS:-60}" LOADTEST_MAX_CONNECTIONS="${MAX_CONNECTIONS:-200}"

compose() { docker compose -f compose.yaml -f compose.loadtest.yaml "$@"; }
sql() { compose exec -T db psql -U app -d app_loadtest -Atq -v ON_ERROR_STOP=1 -c "$1"; }
console() { compose exec -T app php bin/console "$@"; }

# The stand-ins keep their data inside their containers, so removing them empties them.
# These two are the load test's own: the development ones, and their data, stay as they are.
remove_stand_ins() { compose rm --stop --force payments-loadtest mail-loadtest; }

# Starts everything except worker-external, with an empty payment stand-in.
switch_to_loadtest_stack() {
  echo "--- Switching to the load test stack"
  # Both workers first, so that nothing keeps working on the development data.
  compose stop worker worker-external
  remove_stand_ins
  compose up -d --wait db
  # Debug is off, so Symfony never notices changed code: rebuild the cache first.
  compose run --rm --no-deps app php bin/console cache:clear
  compose run --rm app php bin/console doctrine:database:create --if-not-exists
  compose run --rm app php bin/console doctrine:migrations:migrate --no-interaction --allow-no-migration
  compose up -d --wait db app nginx worker payments-loadtest mail-loadtest
  sql 'CREATE EXTENSION IF NOT EXISTS pg_stat_statements'
}

# Empties the database and fills it again. Only then does worker-external start: it would
# send refunds left by the last run to a stand-in that no longer knows their charges, and
# the stand-in would refuse them.
prepare_data() {
  echo "--- Preparing the data"
  console app:loadtest:prepare --runners="$RUNNERS" --spots="$SPOTS" | tee "$OUT/prepare.txt"
  compose up -d --wait worker-external
}

check_settings() {
  echo "--- Checking what is really running"
  local processes
  processes=$(compose exec -T app sh -c 'for f in /proc/[0-9]*/cmdline; do tr "\0" " " < "$f"; echo; done 2> /dev/null')
  workers=$(grep -c '^php-fpm: pool www' <<< "$processes" || true)
  payment_workers=$(grep -c '^php-fpm: pool payments' <<< "$processes" || true)
  max_connections=$(sql 'SHOW max_connections')
  {
    echo "PHP-FPM workers: $workers"
    echo "PHP-FPM payment workers: $payment_workers"
    echo "max_connections: $max_connections"
    console about | grep -E '^ +(Environment|Debug) '
    for service in app worker worker-external; do
      echo "$service database: $(compose exec -T "$service" php bin/console dbal:run-sql 'SELECT current_database() AS db' | grep _ | tr -d ' ')"
    done
  } | tee "$OUT/settings.txt"
  if [ "$workers" != "$LOADTEST_WORKERS" ] || [ "$payment_workers" != 30 ] || [ "$max_connections" != "$LOADTEST_MAX_CONNECTIONS" ]; then
    echo "Expected $LOADTEST_WORKERS workers, 30 payment workers and max_connections=$LOADTEST_MAX_CONNECTIONS." >&2
    exit 1
  fi
}

# Prints one number from the stand-in's GET /totals: charges, chargedCents, refunds or
# refundedCents. PHP asks, because the image has no curl.
stand_in_total() {
  compose exec -T payments-loadtest php -r \
    'echo json_decode(file_get_contents("http://127.0.0.1:8080/totals"), true)[$argv[1]];' "$1"
}

# Prints how many rows of a table have a status.
count_rows() {
  sql "SELECT
      count(*)
  FROM $1
  WHERE status = '$2';"
}

# Prints "payments refunds emails", the number of each that is still pending.
pending_work() {
  sql "SELECT
      (SELECT count(*) FROM payments WHERE status = 'pending')
      || ' ' || (SELECT count(*) FROM refunds WHERE status = 'pending')
      || ' ' || (SELECT count(*) FROM outbox_emails WHERE status = 'pending');"
}

# Waits up to 5 minutes, the limit for payments in NFR-3, until nothing is pending.
# Returns 1 if something still is.
wait_for_pending_work() {
  local started=$SECONDS pending
  while true; do
    pending=$(pending_work)
    if [ "$pending" = '0 0 0' ]; then
      echo "nothing pending after: $((SECONDS - started)) s"
      return 0
    fi
    if [ $((SECONDS - started)) -ge 300 ]; then
      echo "still pending after 5 minutes (payments refunds emails): $pending"
      return 1
    fi
    sleep 2
  done
}

# Returns 1 if the normal stack could not be started.
restore_normal_stack() {
  echo "--- Restoring the normal stack"
  # First, so that the load test's external worker can't finish its work on a stand-in that
  # is gone. "up" then recreates every container with its normal settings.
  compose stop worker-external || true
  remove_stand_ins || true
  if ! docker compose up -d --wait; then
    echo "Could not restore the normal stack. Run: make up" >&2
    return 1
  fi
}
