#!/usr/bin/env bash
set -u

usage() {
    cat <<'USAGE'
usage: scripts/verify-release-layout.sh [--config=<file>]

Checks the release-directory layout deploy/release.sh maintains on this host:
current -> releases/<id>, shared .env and storage, compiled caches, source
ownership, the WorkingDirectory of every unit, the nginx document roots and the
smoke URLs. Reads the same config file as deploy/release.sh.

Exit 0 = the layout is complete. Exit 1 = a check failed. Exit 2 = it could not run.
USAGE
}

CONFIG="${RELEASE_CONFIG:-/etc/edugames-release.conf}"
for arg in "$@"; do
    case "$arg" in
        --config=*) CONFIG="${arg#--config=}" ;;
        -h|--help) usage; exit 0 ;;
        *) usage >&2; exit 2 ;;
    esac
done

[ -f "$CONFIG" ] || { echo "config not found: $CONFIG" >&2; exit 2; }

APP_BASE=""
APP_USER="www"
SOURCE_OWNER="root"
UNITS=""
ONESHOT_UNITS=""
NGINX_VHOSTS=""
SMOKE_URLS=""
. "$CONFIG"

[ -n "$APP_BASE" ] || { echo "APP_BASE is not set in $CONFIG" >&2; exit 2; }

FAILURES=0
fail() { echo "  FAIL  $1"; FAILURES=$((FAILURES + 1)); }
pass() { echo "  ok    $1"; }

resolves_to() {
    [ -e "$1" ] && [ "$(cd "$1" 2>/dev/null && pwd -P || readlink -f "$1")" = "$(cd "$2" 2>/dev/null && pwd -P || readlink -f "$2")" ]
}

echo "release layout ($APP_BASE)"

CURRENT="$APP_BASE/current"
if [ ! -L "$CURRENT" ]; then
    fail "$CURRENT is not a symlink"
    echo
    echo "$FAILURES check(s) failed."
    exit 1
fi

TARGET="$(readlink "$CURRENT")"
case "$TARGET" in
    releases/*) pass "current -> $TARGET" ;;
    *) fail "current points outside releases/: $TARGET" ;;
esac
REAL="$(readlink -f "$CURRENT")"
[ -d "$REAL" ] && pass "active release exists" || fail "active release $REAL is missing"

if resolves_to "$CURRENT/.env" "$APP_BASE/shared/.env"; then pass ".env is shared"; else fail ".env does not resolve to shared/.env"; fi
if resolves_to "$CURRENT/storage" "$APP_BASE/shared/storage"; then pass "storage is shared"; else fail "storage does not resolve to shared/storage"; fi
if resolves_to "$CURRENT/public/storage" "$APP_BASE/shared/storage/app/public"; then pass "public/storage is shared"; else fail "public/storage does not resolve to shared/storage/app/public"; fi

for CACHE in config.php routes-v7.php events.php; do
    [ -f "$REAL/bootstrap/cache/$CACHE" ] && pass "bootstrap/cache/$CACHE present" || fail "bootstrap/cache/$CACHE missing — the release was not cached"
done

OWNER="$(stat -c '%U' "$REAL/bootstrap/cache" 2>/dev/null || echo '?')"
[ "$OWNER" = "$APP_USER" ] && pass "bootstrap/cache owned by $APP_USER" || fail "bootstrap/cache owned by $OWNER, not $APP_USER"
CONFIG_MODE="$(stat -c '%a' "$REAL/bootstrap/cache/config.php" 2>/dev/null || echo '?')"
[ "${CONFIG_MODE: -1}" = 0 ] && pass "cached config not world-readable ($CONFIG_MODE)" || fail "bootstrap/cache/config.php is mode $CONFIG_MODE: every local account can read the production secrets"

if [ -n "$SOURCE_OWNER" ]; then
    OWNER="$(stat -c '%U' "$REAL/artisan" 2>/dev/null || echo '?')"
    [ "$OWNER" = "$SOURCE_OWNER" ] && pass "source owned by $SOURCE_OWNER" || fail "source owned by $OWNER, not $SOURCE_OWNER"
    if [ "$(id -u)" = "0" ]; then
        if runuser -u "$APP_USER" -- test -w "$REAL/app"; then
            fail "$APP_USER can write the application source"
        else
            pass "$APP_USER cannot write the application source"
        fi
    fi
fi

if [ -n "$UNITS$ONESHOT_UNITS" ]; then
    if command -v systemctl >/dev/null 2>&1; then
        for UNIT in $UNITS $ONESHOT_UNITS; do
            DIR="$(systemctl show -p WorkingDirectory --value "$UNIT" 2>/dev/null)"
            [ "$DIR" = "$CURRENT" ] && pass "$UNIT runs from current" || fail "$UNIT WorkingDirectory is '${DIR:-unset}', not $CURRENT"
        done
        for UNIT in $UNITS; do
            [ "$(systemctl is-active "$UNIT" 2>/dev/null)" = "active" ] && pass "$UNIT active" || fail "$UNIT is not active"
        done
    else
        fail "systemctl not on PATH — units unchecked"
    fi
fi

for VHOST in $NGINX_VHOSTS; do
    if [ ! -f "$VHOST" ]; then
        fail "nginx vhost missing: $VHOST"
    elif grep -qE "^[[:space:]]*root[[:space:]]+$CURRENT/public;" "$VHOST"; then
        pass "$(basename "$VHOST") serves current/public"
    else
        fail "$(basename "$VHOST") root is not $CURRENT/public"
    fi
done

for URL in $SMOKE_URLS; do
    CODE="$(curl -sS -o /dev/null -w '%{http_code}' --max-time 15 "$URL" 2>/dev/null || true)"
    case "$CODE" in
        [23][0-9][0-9]) pass "$URL $CODE" ;;
        *) fail "$URL answered ${CODE:-nothing}" ;;
    esac
done

echo
if [ "$FAILURES" -gt 0 ]; then
    echo "$FAILURES check(s) failed."
    exit 1
fi
echo "Release layout verified."
