#!/usr/bin/env bash
# Checks the payment pool (D-36) over real HTTP: payments queue for workers of their own, and
# nginx answers in JSON when it gets no answer from PHP. Runs on the host, as part of
# "make test", and needs "make up" first.
#
# It starts its own PHP-FPM (with one payment worker), nginx and payment stand-in on a network
# of its own, and uses its own database, app_pool_loadtest, on the normal "db". It removes all
# of that when it ends, and what an interrupted run left behind when it starts. So only one
# run at a time works on a machine.
#
# Security: Never print the session cookies. They stay in the PHP container.
set -euo pipefail
cd "$(dirname "$0")/../.."

network=start-line-pool-test
app=$network-app
nginx=$network-nginx
payments=$network-payments
database=app_pool_loadtest
work=''

psql_on() { docker compose exec -T db psql -U app -d "$1" -Atq -v ON_ERROR_STOP=1 "${@:2}"; }

# Removes only what this script creates, by name.
remove_all() {
  local failed=0
  # "-f" also kills running ones, and says nothing about ones that don't exist.
  docker rm -f -v "$app" "$nginx" "$payments" > /dev/null || failed=1
  if docker network inspect "$network" > /dev/null 2>&1; then
    docker network rm "$network" > /dev/null || failed=1
  fi
  # FORCE ends connections that are still open to it.
  psql_on postgres -c 'SET client_min_messages = warning;' \
    -c "DROP DATABASE IF EXISTS $database WITH (FORCE);" || failed=1
  return "$failed"
}

clean_up() {
  status=$?
  trap - EXIT
  # A second Ctrl+C must not stop the clean-up.
  trap '' INT TERM
  if ! remove_all; then
    echo "Could not remove everything. Look for $network-* containers, the network $network and the database $database." >&2
    status=1
  fi
  if [ -n "$work" ]; then rm -rf "$work"; fi
  exit "$status"
}
# The copy of the real nginx config, made below, gives up after 3 seconds instead of 60.
if ! grep -q 'fastcgi_read_timeout 60s;' docker/nginx/default.conf; then
  echo "FAILED  docker/nginx/default.conf has no 'fastcgi_read_timeout 60s;' to shorten" >&2
  exit 1
fi

db=$(docker compose ps -q db)
app_image=$(docker compose ps -aq app | xargs -r docker inspect --format '{{.Config.Image}}')
nginx_image=$(docker compose ps -aq nginx | xargs -r docker inspect --format '{{.Config.Image}}')
if [ -z "$db" ] || [ -z "$app_image" ] || [ -z "$nginx_image" ]; then
  echo "The stack isn't there. Run: make up" >&2
  exit 1
fi
# The network that Compose made, which is where "db" is.
compose_network=$(docker inspect --format '{{range $name, $_ := .NetworkSettings.Networks}}{{$name}}{{end}}' "$db")

trap clean_up EXIT
trap 'exit 130' INT
trap 'exit 143' TERM

work=$(mktemp -d)
sed 's/fastcgi_read_timeout 60s;/fastcgi_read_timeout 3s;/' docker/nginx/default.conf > "$work/default.conf"

remove_all
psql_on postgres -c "CREATE DATABASE $database;"
docker network create "$network" > /dev/null

# The names other than "app" are this script's own: on the Compose network, "nginx" and
# "payments" are the normal stack's containers.
docker run -d --name "$payments" --network "$network" --network-alias pool-test-payments --init \
  --user "$(id -u):$(id -g)" -e PHP_CLI_SERVER_WORKERS=4 -v "$PWD/stand-ins/payments:/stand-in:ro" \
  "$app_image" php -d display_errors=0 -d zend.exception_ignore_args=1 -S 0.0.0.0:8080 /stand-in/index.php > /dev/null

# A shell is the main process, so that the container, and its address, outlive PHP-FPM. The
# empty /app/var of its own keeps it away from the compiled cache of "make loadtest".
docker create --name "$app" --network "$network" --network-alias app --user "$(id -u):$(id -g)" \
  -e APP_ENV=loadtest \
  -e "DATABASE_URL=postgresql://app:app@db:5432/$database?serverVersion=18&charset=utf8" \
  -e PAYMENT_PROVIDER_URL=http://pool-test-payments:8080 \
  -v "$PWD/backend:/app" --tmpfs /app/var:mode=1777 \
  -v "$PWD/docker/tests/fpm-one-payment-worker.conf:/usr/local/etc/php-fpm.d/zz-edge.conf:ro" \
  "$app_image" sh -c 'php-fpm & while :; do sleep 1; done' > /dev/null
docker network connect "$compose_network" "$app"
docker start "$app" > /dev/null

# nginx looks up "app" when it starts, so PHP's container is started first.
docker run -d --name "$nginx" --network "$network" --network-alias pool-test-nginx \
  -v "$work/default.conf:/etc/nginx/conf.d/default.conf:ro" -v "$PWD/backend/public:/app/public:ro" \
  "$nginx_image" > /dev/null

# Shell functions for the scripts that run inside the PHP container.
helpers='
url=http://pool-test-nginx
json() { php -r "echo json_decode(file_get_contents(\$argv[1]), true)$2;" "$1"; }
cookie() { json /tmp/sessions.json "[\"cookies\"][$1]"; }
charges() { curl -sS --max-time 5 http://pool-test-payments:8080/totals | php -r "echo json_decode(stream_get_contents(STDIN))->charges;"; }

# request NAME CURL-ARGUMENTS: saves the body in /tmp/NAME.body, and "status seconds type" in
# /tmp/NAME.meta. The status is 000 if there was no answer.
request() {
  local name=$1; shift
  : > "/tmp/$name.body"
  curl -sS -o "/tmp/$name.body" -w "%{http_code} %{time_total} %{content_type}\n" --max-time 20 "$@" > "/tmp/$name.meta" || true
}

# pay NAME RUNNER ORDER [PATH-PREFIX]: the same runner and order always send the same key.
pay() {
  request "$1" -H "Cookie: $(cookie "$2")" -H "Content-Type: application/json" \
    -H "Idempotency-Key: pool-test-payment-$2" \
    -d "{\"participant\":{\"name\":\"Runner $2\",\"birthDate\":\"1990-05-17\",\"emergencyContact\":{\"name\":\"Pool Test\",\"phone\":\"555-0100\"}},\"waiverAccepted\":true,\"paymentToken\":\"tok_slow\"}" \
    "$url${4:-}/orders/$3/payments"
}

# The processes whose title starts with $1, as PHP-FPM names them.
processes() {
  local f
  for f in /proc/[0-9]*/cmdline; do
    case "$(tr "\0" " " 2> /dev/null < "$f")" in "$1"*) f=${f%/cmdline}; echo "${f#/proc/}" ;; esac
  done
}
'
# inside SCRIPT [ARGUMENTS]: runs a bash script in the PHP container, with the functions above.
inside() { docker exec "$app" bash -c "$helpers$1" inside "${@:2}"; }
console() { docker exec "$app" php bin/console "$@"; }

# wait_for SECONDS COMMAND: runs the command until it succeeds. Returns 1 after the deadline.
wait_for() {
  local deadline=$((SECONDS + $1))
  until "${@:2}" > /dev/null 2>&1; do
    [ "$SECONDS" -lt "$deadline" ] || return 1
    sleep 0.2
  done
}

# The two PHP-FPM ports and the stand-in.
listening() {
  inside 'for address in 127.0.0.1:9000 127.0.0.1:9001 pool-test-payments:8080 pool-test-nginx:80; do
    (exec 3<> "/dev/tcp/${address%:*}/${address#*:}") || exit 1
  done'
}
if ! wait_for 30 listening; then
  echo "FAILED  PHP-FPM (ports 9000 and 9001), nginx or the stand-in did not start" >&2
  # Only what was logged while starting: no request has been sent yet.
  docker logs --tail 20 "$app" >&2 || true
  docker logs --tail 20 "$nginx" >&2 || true
  exit 1
fi

console doctrine:migrations:migrate --no-interaction --quiet
console app:loadtest:prepare --runners=3 --spots=3 --base-url=http://pool-test-nginx \
  --sessions-file=/tmp/sessions.json > /dev/null

failures=0
# check NAME ACTUAL EXPECTED
check() {
  if [ "$2" = "$3" ]; then
    echo "ok      $1: $2"
  else
    echo "FAILED  $1: $2, expected $3"
    failures=$((failures + 1))
  fi
}
# check_seconds NAME SECONDS AT-LEAST BELOW
check_seconds() {
  if awk -v s="$2" -v low="$3" -v high="$4" 'BEGIN { exit !(s >= low && s < high) }'; then
    echo "ok      $1: $2 s"
  else
    echo "FAILED  $1: $2 s, expected at least $3 and under $4"
    failures=$((failures + 1))
  fi
}
# Sets status, seconds, type and body from a request's two files.
answer() {
  read -r status seconds type <<< "$(inside 'cat "/tmp/$1.meta"' "$1")"
  body=$(inside 'cat "/tmp/$1.body"' "$1")
}
unknown='{"error":"payment_result_unknown"}'
# check_unknown NAME REQUEST STATUS: nginx's own answer when it has none from PHP.
check_unknown() {
  answer "$2"
  check "$1, status" "$status" "$3"
  check "$1, body" "$body" "$unknown"
  check "$1, content type" "$type" application/json
}

event=$(inside 'json /tmp/sessions.json "[\"eventId\"]"')
distance=$(inside 'json /tmp/sessions.json "[\"distanceId\"]"')
orders=()
for runner in 0 1 2; do
  orders+=("$(inside 'request hold -H "Cookie: $(cookie "$1")" -H "Content-Type: application/json" -d "{\"distanceId\":$2}" "$url/holds"
    json /tmp/hold.body "[\"orderId\"]"' "$runner" "$distance")")
done

# The first request to a pool is slow, because PHP compiles what it uses. One of each here,
# so that the timed ones below are not. Order 999999 doesn't exist, so nothing is written.
inside 'request event "$url/events/$1"; pay warm 2 999999' "$event"
answer event
check 'event page before any payment' "$status" 200
answer warm
check 'payment for a missing order' "$status" 404
check 'payment workers, with the test override' "$(inside 'processes "php-fpm: pool payments" | wc -l')" 1

echo "--- A second slow payment queues behind the first"
result=$(inside '
  pay a 0 "$1" & a=$!
  sleep 0.2
  pay b 1 "$2" & b=$!
  sleep 0.3
  request event "$url/events/$3"
  if kill -0 "$a" && kill -0 "$b"; then echo waiting; else echo finished; fi
  wait
' "${orders[0]}" "${orders[1]}" "$event")
answer event
check 'event page while both payments wait' "$status" 200
check_seconds 'event page time' "$seconds" 0 1
check 'both payments when the event page had answered' "$result" waiting
answer a
check 'first payment' "$status" 200
check_unknown 'queued payment' b 504
answer b
check_seconds 'queued payment, given up by nginx after' "$seconds" 2.9 8

inside 'pay b 1 "$1"' "${orders[1]}"
answer b
check 'the same payment again' "$status" 200
check 'the same payment again, result' "${body%%,*}" '{"status":"confirmed"'
check 'charges at the stand-in' "$(inside charges)" 2
check 'payments and confirmed registrations' "$(psql_on "$database" -c "SELECT
    (SELECT count(*) FROM payments) || ' ' || (SELECT count(*) FROM registrations WHERE status = 'confirmed');")" '2 2'

echo "--- The payment worker dies after the charge"
inside '
  pay c 2 "$1" &
  # The stand-in saves the charge, then waits 2 seconds before it answers.
  deadline=$((SECONDS + 10))
  until [ "$(charges)" = 3 ]; do
    [ "$SECONDS" -lt "$deadline" ] || break
    sleep 0.05
  done
  kill -9 $(processes "php-fpm: pool payments")
  wait
' "${orders[2]}"
check_unknown 'payment whose worker was killed' c 502
inside 'pay c 2 "$1"' "${orders[2]}"
answer c
check 'the same payment again' "$status" 202
check 'the same payment again, body' "$body" '{"status":"pending"}'
check 'charges at the stand-in' "$(inside charges)" 3

echo "--- PHP-FPM is gone"
inside 'kill -QUIT $(processes "php-fpm: master process")'
fpm_gone() { [ -z "$(inside 'processes php-fpm:')" ]; }
wait_for 20 fpm_gone || { echo "FAILED  PHP-FPM did not stop" >&2; exit 1; }
inside '
  pay direct 0 "$1"
  pay front 0 "$1" /index.php
  request event "$url/events/1"
' 1
check_unknown 'POST /orders/1/payments' direct 502
check_unknown 'POST /index.php/orders/1/payments' front 502
answer event
check 'GET /events/1, status' "$status" 502
case "$body" in *payment_result_unknown*) other=payment_result_unknown ;; *) other='nginx'\''s own page' ;; esac
check 'GET /events/1, body' "$other" 'nginx'\''s own page'

if [ "$failures" -gt 0 ]; then
  echo "FAIL: $failures checks failed"
  # Paths and statuses only: nginx logs no cookies, bodies or query strings.
  docker logs --tail 30 "$nginx" >&2 || true
  exit 1
fi
echo "PASS: the payment pool"
