#!/usr/bin/env bash
# Checks which values in backend/.env.local make the Makefile generate APP_SECRET. Runs on
# throwaway copies, on the host, as part of "make test".
set -euo pipefail
cd "$(dirname "$0")/../.."
work=$(mktemp -d)
trap 'rm -rf "$work"' EXIT
mkdir "$work/backend"
cp Makefile "$work/"

failed=0
check() { # expected, value as written after APP_SECRET=
  printf 'APP_SECRET=%s\n' "$2" > "$work/backend/.env.local"
  make -s -C "$work" backend/.env.local > /dev/null
  if [ "$(wc -l < "$work/backend/.env.local")" -gt 1 ]; then got=generated; else got=kept; fi
  if [ "$got" != "$1" ]; then
    echo "APP_SECRET=$2: expected $1, got $got" >&2
    failed=1
  fi
}

# Empty to Symfony's Dotenv, or only unquoted spaces.
for value in '' '""' "''" '   '; do check generated "$value"; done
# Not empty to Symfony, so never replaced.
for value in abc '"abc"' "'abc'" '" abc"' "' abc'" '"   "'; do check kept "$value"; done
exit "$failed"
