#!/usr/bin/env bash
# Sauvegarde quotidienne de la base (lancée par cron sous l'utilisateur postgres) : garde 14 jours.
# À copier régulièrement hors du serveur : voir docs/deploiement.md.
set -euo pipefail

DB="${DB_NAME:-maracana}"
DIR="${BACKUP_DIR:-/var/backups/maracana}"
KEEP_DAYS="${KEEP_DAYS:-14}"

mkdir -p "$DIR"
FILE="$DIR/$DB-$(date +%F-%H%M).sql.gz"
pg_dump --no-owner "$DB" | gzip > "$FILE"
find "$DIR" -name "$DB-*.sql.gz" -mtime +"$KEEP_DAYS" -delete
echo "$(date '+%F %T') sauvegarde : $FILE ($(du -h "$FILE" | cut -f1))"
