#!/usr/bin/env bash
# Encrypted MySQL backup for edugames.uz (docs/production-operations.md, "Backup and Restore").
#
#   scripts/backup-database.sh [--what=db|files|all]
#
# Run by deploy/systemd/edugames-backup.timer. Every input is an environment
# variable so no credential ever reaches the process arguments, where `ps` would
# show it: the MySQL user is read from a 0600 defaults file, never from --password.
#
# Required:
#   BACKUP_DIR            destination directory, which must already contain the
#                         marker file .edugames-backups — retention deletes files
#                         in this directory, and the marker is what stops a
#                         mistyped path from sweeping something else
#   BACKUP_RECIPIENT      age public key, or a gpg recipient when age is absent.
#                         Unset is refused: an unencrypted dump of this database
#                         is the worst artifact this host can produce
#   MYSQL_DEFAULTS_FILE   default /etc/mysql/edugames-backup.cnf, mode 0600,
#                         holding [client] user/password/host for a user with
#                         SELECT, LOCK TABLES, SHOW VIEW, TRIGGER, EVENT
#   BACKUP_DATABASE       the schema name
#
# Optional:
#   BACKUP_REMOTE            rsync target for the off-host copy; verify-backups.sh
#                            reports its absence as a gap rather than failing here
#   BACKUP_RETENTION_DAYS    default 30
#   APP_ROOT                 default /var/www/edugames/current, used by --what=files
#
# Exit 0 = the backup was written, encrypted and (when configured) copied off-host.
# Exit 1 = it was not. Exit 2 = the configuration is incomplete; that is not a pass.

set -euo pipefail

WHAT="db"
for arg in "$@"; do
    case "$arg" in
        --what=*) WHAT="${arg#--what=}" ;;
        *) echo "unknown argument: $arg" >&2; exit 2 ;;
    esac
done

case "$WHAT" in
    db|files|all) ;;
    *) echo "--what must be db, files or all" >&2; exit 2 ;;
esac

BACKUP_DIR="${BACKUP_DIR:-}"
BACKUP_RECIPIENT="${BACKUP_RECIPIENT:-}"
MYSQL_DEFAULTS_FILE="${MYSQL_DEFAULTS_FILE:-/etc/mysql/edugames-backup.cnf}"
BACKUP_DATABASE="${BACKUP_DATABASE:-}"
BACKUP_REMOTE="${BACKUP_REMOTE:-}"
BACKUP_RETENTION_DAYS="${BACKUP_RETENTION_DAYS:-30}"
APP_ROOT="${APP_ROOT:-/var/www/edugames/current}"

fail_config() {
    echo "backup: $1" >&2
    exit 2
}

[ -n "$BACKUP_DIR" ] || fail_config "BACKUP_DIR is unset"
[ -d "$BACKUP_DIR" ] || fail_config "BACKUP_DIR does not exist: $BACKUP_DIR"
[ -f "$BACKUP_DIR/.edugames-backups" ] || fail_config "missing marker $BACKUP_DIR/.edugames-backups — create it once, deliberately, so retention can never run against the wrong directory"
[ -n "$BACKUP_RECIPIENT" ] || fail_config "BACKUP_RECIPIENT is unset — an unencrypted backup is refused"

if command -v age >/dev/null 2>&1; then
    encrypt() { age --recipient "$BACKUP_RECIPIENT" --output "$1"; }
    SUFFIX="age"
elif command -v gpg >/dev/null 2>&1; then
    encrypt() { gpg --batch --yes --trust-model always --encrypt --recipient "$BACKUP_RECIPIENT" --output "$1"; }
    SUFFIX="gpg"
else
    fail_config "neither age nor gpg is installed — nothing can encrypt the dump"
fi

STAMP="$(date -u +%Y%m%dT%H%M%SZ)"
STATUS="$BACKUP_DIR/last-backup.json"
WROTE=""

write_status() {
    # Read by scripts/verify-backups.sh. No credential, no host name, no path
    # outside BACKUP_DIR.
    printf '{"completed_at":"%s","what":"%s","artifacts":[%s],"off_host":%s}\n' \
        "$(date -u +%Y-%m-%dT%H:%M:%SZ)" "$WHAT" "$1" \
        "$([ -n "$BACKUP_REMOTE" ] && echo true || echo false)" > "$STATUS"
}

backup_db() {
    [ -n "$BACKUP_DATABASE" ] || fail_config "BACKUP_DATABASE is unset"
    [ -f "$MYSQL_DEFAULTS_FILE" ] || fail_config "missing $MYSQL_DEFAULTS_FILE"

    OUT="$BACKUP_DIR/edugames-db-$STAMP.sql.gz.$SUFFIX"

    local dump_help
    local -a gtid=()
    dump_help="$(mysqldump --help 2>/dev/null || true)"
    case "$dump_help" in
        *--set-gtid-purged*) gtid=(--set-gtid-purged=OFF) ;;
    esac

    # --single-transaction is the consistent read on InnoDB and takes no lock the
    # application can feel. This is a read: the backup user holds no write grant.
    # The schema is named positionally, never through --databases: that flag writes
    # CREATE DATABASE and USE into the dump, so a restore drill into a new schema
    # would land on the live one. The drill names its target on the mysql side.
    mysqldump --defaults-file="$MYSQL_DEFAULTS_FILE" \
        --single-transaction --quick --routines --triggers --events \
        "${gtid[@]}" --no-tablespaces \
        "$BACKUP_DATABASE" \
        | gzip -6 \
        | encrypt "$OUT.partial"

    # Renamed only once every stage above exited 0, so a truncated dump never
    # takes the name verify-backups.sh reads as the newest good backup.
    mv "$OUT.partial" "$OUT"
    echo "wrote $(basename "$OUT") ($(wc -c < "$OUT") bytes)"
    WROTE="$OUT"
}

backup_files() {
    [ -d "$APP_ROOT/storage/app" ] || fail_config "missing $APP_ROOT/storage/app"

    OUT="$BACKUP_DIR/edugames-files-$STAMP.tar.gz.$SUFFIX"

    tar --create --gzip --directory "$APP_ROOT/storage" ./app \
        | encrypt "$OUT.partial"

    mv "$OUT.partial" "$OUT"
    echo "wrote $(basename "$OUT") ($(wc -c < "$OUT") bytes)"
    WROTE="$OUT"
}

ARTIFACTS=""
case "$WHAT" in
    db) backup_db; ARTIFACTS="\"$(basename "$WROTE")\"" ;;
    files) backup_files; ARTIFACTS="\"$(basename "$WROTE")\"" ;;
    all)
        backup_db; DB_FILE="$(basename "$WROTE")"
        backup_files; ARTIFACTS="\"$DB_FILE\",\"$(basename "$WROTE")\""
        ;;
esac

if [ -n "$BACKUP_REMOTE" ]; then
    rsync --archive --partial "$BACKUP_DIR"/edugames-*."$SUFFIX" "$BACKUP_REMOTE"
    echo "copied off-host to $BACKUP_REMOTE"
fi

# Retention runs last and only over this directory's own encrypted artifacts, so a
# failed dump above never takes the previous good one with it.
if [ "$BACKUP_RETENTION_DAYS" -gt 0 ] 2>/dev/null; then
    find "$BACKUP_DIR" -maxdepth 1 -type f -name "edugames-*.$SUFFIX" \
        -mtime "+$BACKUP_RETENTION_DAYS" -delete
fi

write_status "$ARTIFACTS"
