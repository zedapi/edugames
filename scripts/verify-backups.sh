#!/usr/bin/env bash
# Verify the backups the runbook requires actually exist (docs/production-operations.md,
# "Backup and Restore").
#
#   BACKUP_DIR=/srv/backups/edugames scripts/verify-backups.sh
#
# THIS SCRIPT ONLY WORKS ON THE HOST THAT HOLDS THE BACKUPS. It reads the
# directory and the status file scripts/backup-database.sh writes; it never
# connects to MySQL and never decrypts anything, so it can run as a user with no
# access to either. What it cannot prove is that a backup restores — that is the
# drill, and the drill's date is the last check below.
#
# Thresholds: BACKUP_MAX_AGE_HOURS (26), BACKUP_MIN_BYTES (1048576),
# BACKUP_DRILL_MAX_DAYS (90).
#
# Exit 0 = every check holds. Exit 1 = at least one does not.
# Exit 2 = the check could not run at all; that is not a pass.

set -euo pipefail

BACKUP_DIR="${BACKUP_DIR:-}"
MAX_AGE_HOURS="${BACKUP_MAX_AGE_HOURS:-26}"
MIN_BYTES="${BACKUP_MIN_BYTES:-1048576}"
DRILL_MAX_DAYS="${BACKUP_DRILL_MAX_DAYS:-90}"

FAILURES=0
CHECKED=0

fail() { echo "  FAIL  $1"; FAILURES=$((FAILURES + 1)); CHECKED=$((CHECKED + 1)); }
pass() { echo "  ok    $1"; CHECKED=$((CHECKED + 1)); }

[ -n "$BACKUP_DIR" ] || { echo "BACKUP_DIR is unset" >&2; exit 2; }
[ -d "$BACKUP_DIR" ] || { echo "BACKUP_DIR does not exist: $BACKUP_DIR" >&2; exit 2; }

echo "backups ($BACKUP_DIR)"

newest() {
    find "$BACKUP_DIR" -maxdepth 1 -type f -name "$1" -printf '%T@ %s %p\n' 2>/dev/null \
        | sort -rn | head -n "${2:-1}" | tail -n 1
}

DB_NEWEST="$(newest 'edugames-db-*.age')"
[ -n "$DB_NEWEST" ] || DB_NEWEST="$(newest 'edugames-db-*.gpg')"

if [ -z "$DB_NEWEST" ]; then
    fail "no encrypted database backup in $BACKUP_DIR"
else
    DB_MTIME="${DB_NEWEST%% *}"
    DB_REST="${DB_NEWEST#* }"
    DB_SIZE="${DB_REST%% *}"
    DB_NAME="$(basename "${DB_REST#* }")"
    AGE_HOURS=$(( ( $(date +%s) - ${DB_MTIME%.*} ) / 3600 ))

    if [ "$AGE_HOURS" -le "$MAX_AGE_HOURS" ]; then
        pass "newest database backup $DB_NAME is ${AGE_HOURS}h old"
    else
        fail "newest database backup $DB_NAME is ${AGE_HOURS}h old, over the ${MAX_AGE_HOURS}h threshold"
    fi

    if [ "$DB_SIZE" -ge "$MIN_BYTES" ]; then
        pass "newest database backup is $DB_SIZE bytes"
    else
        fail "newest database backup is only $DB_SIZE bytes — a dump that failed early still writes a small file"
    fi

    # A backup that silently halves is the shape a partially-dumped schema takes,
    # and age and existence both stay green through it.
    PREV="$(find "$BACKUP_DIR" -maxdepth 1 -type f \( -name 'edugames-db-*.age' -o -name 'edugames-db-*.gpg' \) -printf '%T@ %s\n' 2>/dev/null | sort -rn | sed -n '2p')"
    if [ -n "$PREV" ]; then
        PREV_SIZE="${PREV#* }"
        if [ "$DB_SIZE" -ge $(( PREV_SIZE / 2 )) ]; then
            pass "newest backup is not smaller than half the previous ($PREV_SIZE bytes)"
        else
            fail "newest backup $DB_SIZE bytes is under half the previous $PREV_SIZE bytes"
        fi
    fi
fi

# An unencrypted dump beside the encrypted ones means a run used a path that
# skipped encryption, and the plaintext is the whole database.
PLAIN="$(find "$BACKUP_DIR" -maxdepth 1 -type f \( -name '*.sql' -o -name '*.sql.gz' -o -name '*.tar.gz' -o -name '*.partial' \) 2>/dev/null | head -n 1)"
if [ -z "$PLAIN" ]; then
    pass "no unencrypted or partial artifact in the directory"
else
    fail "unencrypted or partial artifact present: $(basename "$PLAIN")"
fi

STATUS="$BACKUP_DIR/last-backup.json"
if [ -f "$STATUS" ]; then
    if grep -q '"off_host":true' "$STATUS"; then
        pass "the last run copied off-host"
    else
        fail "the last run kept the only copy on this host — set BACKUP_REMOTE"
    fi
else
    fail "no last-backup.json — scripts/backup-database.sh has never completed here"
fi

# The runbook's rule: a backup is not accepted until a restore drill has passed.
# The drill is additive and manual (restore into a new schema, never over the live
# one); this reads the date the operator stamped when it passed.
DRILL="$BACKUP_DIR/.restore-drill"
if [ -f "$DRILL" ]; then
    DRILL_DATE="$(head -n 1 "$DRILL" | tr -d '[:space:]')"
    if DRILL_EPOCH="$(date -d "$DRILL_DATE" +%s 2>/dev/null)"; then
        DRILL_DAYS=$(( ( $(date +%s) - DRILL_EPOCH ) / 86400 ))
        if [ "$DRILL_DAYS" -le "$DRILL_MAX_DAYS" ]; then
            pass "last restore drill $DRILL_DATE (${DRILL_DAYS}d ago)"
        else
            fail "last restore drill $DRILL_DATE is ${DRILL_DAYS}d ago, over the ${DRILL_MAX_DAYS}d threshold"
        fi
    else
        fail "$DRILL does not start with a date this host can parse"
    fi
else
    fail "no $DRILL — no restore drill has been recorded, so no backup here is accepted yet"
fi

echo
if [ "$FAILURES" -gt 0 ]; then
    echo "$FAILURES of $CHECKED backup check(s) failed."
    exit 1
fi

echo "All $CHECKED backup checks hold."
