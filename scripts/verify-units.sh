#!/usr/bin/env sh
# Verify the committed process units are live (ARCH-03).
#
#   scripts/verify-units.sh                      # production names, every committed unit
#   scripts/verify-units.sh --site=lara.edugames.uz
#
# THIS SCRIPT ONLY WORKS ON THE ORIGIN HOST: it asks the local systemd, and
# there is no HTTP probe that proves a worker or a timer is running. Without
# --site the units are read from deploy/systemd/ under their committed
# (production) names, so a unit added later is checked without editing this
# file. Every .service and .timer must be `active` and `enabled`; a unit that is
# active but not enabled was started by hand and dies with the next reboot,
# which is the drift this exists to catch. A Type=oneshot service is fired by
# its timer and idle between ticks, so it is skipped and its timer is checked
# instead.
#
# --site=<name> reads deploy/release/<name>.conf and checks the names that site
# actually runs (UNITS and ONESHOT_UNITS), matching each one by suffix to the
# committed file of the same role: staging runs `lara-`-prefixed units that no
# committed file carries under that name (brief §3.4), and before this flag
# existed staging could not be verified at all. A configured name no committed
# file carries is a failure — that is the install-before-naming gap a deploy
# would hit after its migration has applied. A committed unit the site does not
# run is reported as skipped, which is not a pass.
#
# WHAT THIS PROVES IS NAMES AND STATE, NEVER CONTENTS: the suffix match picks
# the committed file of the same role, not the bytes the host was installed
# from, and nothing here compares the two. A staging unit on its own paths,
# ports and dependency names passes against a committed file carrying
# production's — only `active`, `enabled`, the TZ environment and the three
# hardening settings below are read.
#
# Every service, a oneshot behind its timer included, must run with
# NoNewPrivileges, PrivateTmp and ProtectSystem=full or strict as systemd itself
# reports them, so a unit installed before the committed file gained them fails.
# That is the loaded unit: a process started earlier needs a restart to get them.
#
# Exit 0 = every check holds. Exit 1 = at least one does
# not. Exit 2 = the check could not run at all; that is not a pass.

set -eu

ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
UNIT_DIR="$ROOT/deploy/systemd"
SITE=""

for ARG in "$@"; do
    case "$ARG" in
        --site=*) SITE="${ARG#--site=}" ;;
        -h|--help)
            echo "usage: $0 [--site=<release-config-name>]"
            exit 0
            ;;
        *)
            echo "unknown argument: $ARG" >&2
            exit 2
            ;;
    esac
done

FAILURES=0
CHECKED=0
SKIPPED=0

fail() {
    echo "  FAIL  $1"
    FAILURES=$((FAILURES + 1))
}

pass() {
    echo "  ok    $1"
}

if [ ! -d "$UNIT_DIR" ]; then
    echo "missing $UNIT_DIR — run this from a checkout" >&2
    exit 2
fi

if ! command -v systemctl >/dev/null 2>&1; then
    echo "systemctl not on PATH — run this on the origin host" >&2
    exit 2
fi

PAIRS="$(mktemp "${TMPDIR:-/tmp}/verify-units.XXXXXX")"
USED="$(mktemp "${TMPDIR:-/tmp}/verify-units-used.XXXXXX")"
SERVICES="$(mktemp "${TMPDIR:-/tmp}/verify-units-services.XXXXXX")"
trap 'rm -f "$PAIRS" "$USED" "$SERVICES"' EXIT

# Each line is "<unit name to ask systemd about><tab><committed file it came from>".
committed_for() {
    NAME="$1"
    for FILE in "$UNIT_DIR"/*.service; do
        [ -f "$FILE" ] || continue
        BASE="$(basename "$FILE")"
        case "$NAME" in
            "$BASE"|*"-$BASE") echo "$FILE"; return 0 ;;
        esac
    done
    return 1
}

if [ -n "$SITE" ]; then
    CONF="$ROOT/deploy/release/$SITE.conf"
    if [ ! -f "$CONF" ]; then
        echo "missing $CONF — --site takes a name under deploy/release/" >&2
        exit 2
    fi

    UNITS=""
    ONESHOT_UNITS=""
    . "$CONF"

    echo "process units ($SITE, from deploy/release/$SITE.conf)"

    for NAME in $UNITS $ONESHOT_UNITS; do
        if ! FILE="$(committed_for "$NAME")"; then
            fail "$NAME is named in deploy/release/$SITE.conf but no file under deploy/systemd/ carries it — install it before the config names it, or the deploy fails after its migration has applied"
            continue
        fi

        printf '%s\n' "$NAME" >> "$SERVICES"

        if grep -qE '^Type=oneshot' "$FILE"; then
            TIMER_FILE="${FILE%.service}.timer"
            if [ ! -f "$TIMER_FILE" ]; then
                fail "$NAME is a Type=oneshot service with no committed timer beside it"
                continue
            fi
            printf '%s\n' "$FILE" "$TIMER_FILE" >> "$USED"
            printf '%s\t%s\n' "${NAME%.service}.timer" "$TIMER_FILE" >> "$PAIRS"
        else
            printf '%s\n' "$FILE" >> "$USED"
            printf '%s\t%s\n' "$NAME" "$FILE" >> "$PAIRS"
        fi
    done

    # Timers as well as services: the one unit this host still owes an install is a
    # timer, and a skip loop reading only *.service would never mention it.
    for FILE in "$UNIT_DIR"/*.service "$UNIT_DIR"/*.timer; do
        [ -f "$FILE" ] || continue
        if ! grep -qxF -- "$FILE" "$USED"; then
            echo "  skip  $(basename "$FILE") — $SITE does not run it (not in UNITS or ONESHOT_UNITS)"
            SKIPPED=$((SKIPPED + 1))
        fi
    done
else
    echo "process units (deploy/systemd)"

    for FILE in "$UNIT_DIR"/*.service "$UNIT_DIR"/*.timer; do
        [ -f "$FILE" ] || continue

        case "$FILE" in *.service) basename "$FILE" >> "$SERVICES" ;; esac

        if grep -qE '^Type=oneshot' "$FILE"; then
            continue
        fi

        printf '%s\t%s\n' "$(basename "$FILE")" "$FILE" >> "$PAIRS"
    done
fi

while IFS="$(printf '\t')" read -r UNIT FILE; do
    [ -n "$UNIT" ] || continue
    CHECKED=$((CHECKED + 1))
    STATE="$(systemctl is-active "$UNIT" 2>/dev/null || true)"
    ENABLED="$(systemctl is-enabled "$UNIT" 2>/dev/null || true)"

    if [ "$STATE" != "active" ]; then
        fail "$UNIT is ${STATE:-unknown}"
    elif [ "$ENABLED" != "enabled" ]; then
        fail "$UNIT active but ${ENABLED:-not enabled} — it will not come back after a reboot"
    else
        pass "$UNIT active, enabled"
    fi

    # The two Node servers format row timestamps with the process clock; PHP reads the same
    # rows on app.timezone, so the units pin TZ and a host default of UTC must not leak in.
    case "$UNIT" in
        *game-online.service|*online-quiz.service)
            if systemctl show -p Environment "$UNIT" 2>/dev/null | grep -q 'TZ=Asia/Tashkent'; then
                pass "$UNIT runs with TZ=Asia/Tashkent"
            else
                fail "$UNIT has no TZ=Asia/Tashkent in its environment — room timestamps drift from the PHP readers"
            fi
            ;;
    esac
done < "$PAIRS"

while read -r UNIT; do
    HARDENING="$(systemctl show -p NoNewPrivileges -p PrivateTmp -p ProtectSystem "$UNIT" 2>/dev/null || true)"
    MISSING=""
    printf '%s\n' "$HARDENING" | grep -qx 'NoNewPrivileges=yes' || MISSING="$MISSING NoNewPrivileges"
    printf '%s\n' "$HARDENING" | grep -qx 'PrivateTmp=yes' || MISSING="$MISSING PrivateTmp"
    printf '%s\n' "$HARDENING" | grep -qxE 'ProtectSystem=(full|strict)' || MISSING="$MISSING ProtectSystem"

    if [ -z "$MISSING" ]; then
        pass "$UNIT is set to run hardened"
    else
        fail "$UNIT is set to run without$MISSING — the installed unit lacks the lines deploy/systemd carries"
    fi
done < "$SERVICES"

if [ "$CHECKED" -eq 0 ]; then
    echo "no units to check${SITE:+ for $SITE} in $UNIT_DIR" >&2
    exit 2
fi

echo
SKIP_NOTE=""
if [ "$SKIPPED" -gt 0 ]; then
    SKIP_NOTE=" $SKIPPED committed unit(s) skipped: not run by $SITE."
fi

if [ "$FAILURES" -gt 0 ]; then
    echo "$FAILURES check(s) failed over $CHECKED unit(s).$SKIP_NOTE"
    exit 1
fi

echo "All $CHECKED units are active, enabled and hardened.$SKIP_NOTE"
