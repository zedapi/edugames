#!/usr/bin/env bash
# Deletes queued auth-code mail whose code has already expired (EG-MAIL-02 R9).
#
#     install -m 0755 deploy/postfix/expire-auth-codes.sh /usr/local/bin/edugames-expire-auth-codes.sh
#     install -m 0644 deploy/systemd/edugames-expire-auth-codes.service deploy/systemd/edugames-expire-auth-codes.timer /etc/systemd/system/
#     systemctl daemon-reload && systemctl enable --now edugames-expire-auth-codes.timer
#
# Scope: the local Postfix queue only. Mail that falls back to the Brevo HTTP API
# is outside this queue and follows Brevo's own retry schedule.
#
# `enable_long_queue_ids = yes` is a precondition: short queue ids can repeat, so
# an id read in one pass may name a different message in the next one.
set -uo pipefail

DRY_RUN=0
QUEUE_JSON=""
# Only our own outbound mail is eligible. Inbound mail can sit in the same queue, and
# a sender who sets the two headers themselves must not be able to have it deleted.
SENDER_DOMAIN="${SENDER_DOMAIN:-edugames.uz}"

for arg in "$@"; do
    case "$arg" in
        --dry-run) DRY_RUN=1 ;;
        --queue-json=*) QUEUE_JSON="${arg#*=}" ;;
        -h|--help)
            printf 'usage: %s [--dry-run] [--queue-json=<file>]\n' "$0"
            exit 0
            ;;
        *)
            printf 'unknown argument: %s\n' "$arg" >&2
            exit 2
            ;;
    esac
done

POSTQUEUE_BIN="${POSTQUEUE_BIN:-/usr/sbin/postqueue}"
POSTCAT_BIN="${POSTCAT_BIN:-/usr/sbin/postcat}"
POSTSUPER_BIN="${POSTSUPER_BIN:-/usr/sbin/postsuper}"

now=$(date +%s)
deleted=0
checked=0

read_queue() {
    if [ -n "$QUEUE_JSON" ]; then
        cat -- "$QUEUE_JSON"
    else
        "$POSTQUEUE_BIN" -j
    fi
}

# Prints "<mail-type> <expires-at>" for one queue id, empty when either header is absent.
headers_of() {
    local id="$1"

    "$POSTCAT_BIN" -hq "$id" 2>/dev/null | awk '
        BEGIN { type = ""; expires = "" }
        tolower($1) == "x-eg-mail-type:" { type = $2 }
        tolower($1) == "x-eg-expires-at:" { expires = $2 }
        END { if (type != "" && expires != "") print type " " expires }
    '
}

expired_auth_code() {
    local fields="$1"
    local type="${fields%% *}"
    local expires="${fields##* }"

    [ "$type" = "auth-code" ] || return 1
    case "$expires" in
        ''|*[!0-9]*) return 1 ;;
    esac
    [ "$expires" -lt "$now" ] || return 1
}

while IFS=$'\t' read -r id state sender; do
    [ -n "$id" ] || continue
    case "$state" in
        deferred|active) ;;
        *) continue ;;
    esac

    case "$sender" in
        *@"$SENDER_DOMAIN"|*".$SENDER_DOMAIN") ;;
        *) continue ;;
    esac

    checked=$((checked + 1))
    fields=$(headers_of "$id")
    [ -n "$fields" ] || continue
    expired_auth_code "$fields" || continue

    # The queue moves under us: re-read the headers of this id immediately before
    # the delete and skip it when they no longer match what we decided on.
    recheck=$(headers_of "$id")
    [ "$recheck" = "$fields" ] || continue

    if [ "$DRY_RUN" -eq 1 ]; then
        printf 'would delete %s\n' "$id"
        deleted=$((deleted + 1))
        continue
    fi

    if "$POSTSUPER_BIN" -d "$id" >/dev/null 2>&1; then
        deleted=$((deleted + 1))
    fi
done < <(read_queue | python3 -c '
import json, sys

try:
    payload = sys.stdin.read().strip()
except OSError:
    sys.exit(0)

for line in payload.splitlines():
    line = line.strip()
    if not line:
        continue
    try:
        entry = json.loads(line)
    except ValueError:
        continue
    queue_id = str(entry.get("queue_id", ""))
    queue_name = str(entry.get("queue_name", ""))
    sender = str(entry.get("sender", ""))
    if queue_id:
        print(f"{queue_id}\t{queue_name}\t{sender}")
')

printf 'checked %d queued messages, deleted %d expired auth-code messages\n' "$checked" "$deleted"
