#!/usr/bin/env bash
# Restore a HUNTBAZAAR PostgreSQL custom-format dump.
# Destructive: drops/recreates objects contained in the dump in the target
# database. Stop the queue worker, scheduler, and web traffic first.
# Usage: restore-database.sh <dump-file> --yes
# Requires DB_NAME and libpq connection environment variables.
set -euo pipefail

if [[ $# -ne 2 || "$2" != "--yes" ]]; then
    echo "Usage: $0 <dump-file> --yes" >&2
    exit 2
fi

dump_file="$1"
[[ -f "$dump_file" ]] || { echo "Dump file not found: $dump_file" >&2; exit 1; }
if [[ -z "${DB_NAME:-}" ]]; then
    echo "Set DB_NAME to the PostgreSQL database to restore into" >&2
    exit 2
fi

pg_restore --list "$dump_file" >/dev/null
pg_restore --clean --if-exists --no-owner --no-privileges \
    --single-transaction --exit-on-error --dbname="$DB_NAME" "$dump_file"
echo "Restored $dump_file into $DB_NAME"
