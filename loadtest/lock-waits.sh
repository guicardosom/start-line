#!/usr/bin/env bash
# Five times a second, prints one line about the database until it is stopped:
#   time|sessions waiting for a lock|connections|idle in a transaction|what active sessions wait for
# "connections" counts every client connection, this one included; it is what
# max_connections limits. It keeps one connection open, so it can't be locked
# out half way through.
#
# Stop it with "lock-waits.sh stop": killing "docker compose exec" would leave
# psql running inside the container.
set -euo pipefail

psql_in_db() {
  docker compose -f compose.yaml -f compose.loadtest.yaml exec -T -e PGAPPNAME="$1" db \
    psql -U app -d app_loadtest -Atq -v ON_ERROR_STOP=1
}

if [ "${1:-}" = stop ]; then
  echo "SELECT
      pg_terminate_backend(pid)
  FROM pg_stat_activity
  WHERE application_name = 'lockwaits';" \
    | psql_in_db lockwaits-stop > /dev/null
  exit
fi

psql_in_db lockwaits <<'SQL'
SELECT
    to_char(clock_timestamp(), 'HH24:MI:SS.MS'),
    count(*) FILTER (WHERE wait_event_type = 'Lock'),
    count(*),
    count(*) FILTER (WHERE state = 'idle in transaction'),
    (
        SELECT
            string_agg(waiting_on || '=' || sessions, ' ' ORDER BY sessions DESC)
        FROM (
            SELECT
                coalesce(wait_event_type || ':' || wait_event, 'running') AS waiting_on,
                count(*) AS sessions
            FROM pg_stat_activity
            WHERE backend_type = 'client backend'
                AND state = 'active'
                AND pid <> pg_backend_pid()
            GROUP BY 1
        ) AS active
    )
FROM pg_stat_activity
WHERE backend_type = 'client backend'
\watch 0.2
SQL
