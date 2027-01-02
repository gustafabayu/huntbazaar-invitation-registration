#!/usr/bin/env bash
# Back up the HUNTBAZAAR PostgreSQL database in custom format.
# Connection parameters come from standard libpq environment variables
# (PGHOST, PGPORT, PGUSER, PGPASSWORD or ~/.pgpass); secrets are never read from
# the repository. Required: DB_NAME. Optional: BACKUP_DIR, BACKUP_RETENTION_DAYS,
# BACKUP_SCHEMA (schema-only backup, used for isolated verification).
set -euo pipefail

: "${DB_NAME:?set DB_NAME to the PostgreSQL database to back up}"
BACKUP_DIR="${BACKUP_DIR:-/var/backups/huntbazaar}"
BACKUP_RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-14}"

umask 077
mkdir -p "$BACKUP_DIR"
chmod 700 "$BACKUP_DIR"

stamp="$(date -u +%Y%m%dT%H%M%SZ)"
target="$BACKUP_DIR/huntbazaar-${DB_NAME}-${stamp}.dump"

args=(--format=custom --no-owner --no-privileges --file="$target")
if [[ -n "${BACKUP_SCHEMA:-}" ]]; then
    args+=(--schema="$BACKUP_SCHEMA")
fi

pg_dump "${args[@]}" "$DB_NAME"
pg_restore --list "$target" >/dev/null

find "$BACKUP_DIR" -maxdepth 1 -type f -name "huntbazaar-${DB_NAME}-*.dump" \
    -mtime +"$BACKUP_RETENTION_DAYS" -delete

echo "$target"
