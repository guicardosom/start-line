#!/usr/bin/env bash
# Measures the cost of a new database connection on the idle load test stack,
# then restores the normal stack. Needs one earlier "make loadtest" (it creates
# app_loadtest). Run: HOST_UID=$(id -u) HOST_GID=$(id -g) bash loadtest/connect-cost.sh
set -euo pipefail
cd "$(dirname "$0")/.."

compose() { docker compose -f compose.yaml -f compose.loadtest.yaml "$@"; }
trap 'docker compose up -d --wait' EXIT
compose up -d --wait db app

# CPU the database container has used so far, in microseconds.
db_cpu() { compose exec -T db awk '/^usage_usec/ { print $2 }' /sys/fs/cgroup/cpu.stat; }
sleep 3
before=$(db_cpu)
compose exec -T app php < loadtest/connect-cost.php
after=$(db_cpu)
echo "database CPU for both loops (500 new connections, 1000 queries): $(((after - before) / 1000)) ms"
before=$(db_cpu)
sleep 5
after=$(db_cpu)
echo "database CPU while idle, over 5 s: $(((after - before) / 1000)) ms"
