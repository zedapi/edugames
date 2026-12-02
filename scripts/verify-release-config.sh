#!/usr/bin/env bash
set -u

usage() {
    cat <<'USAGE'
usage: scripts/verify-release-config.sh <host-conf> <repo-conf> [--offline]

Checks a deploy/release.sh config against its committed copy under
deploy/release/ (docs/production-operations.md, "Release directories").

  drift        <host-conf> is byte-for-byte equal to <repo-conf>
  units        every REALTIME_UNITS entry is <unit>=<health-url>, names a
               unit listed in UNITS, and has a non-empty health URL
  drain        REALTIME_DRAIN_SECONDS is a whole number and
               REALTIME_DRAIN_INTERVAL is at least 1
  health       every health URL answers HTTP 200 with a JSON object whose
               rooms field is a whole number; skipped with --offline

Exit 0 = every check holds. Exit 1 = at least one does not.
Exit 2 = a file is missing or unparseable, so nothing was checked.
USAGE
}

HOST_CONF=""
REPO_CONF=""
OFFLINE=0
for arg in "$@"; do
    case "$arg" in
        --offline) OFFLINE=1 ;;
        -h|--help) usage; exit 0 ;;
        -*) usage >&2; exit 2 ;;
        *)
            if [ -z "$HOST_CONF" ]; then HOST_CONF="$arg"
            elif [ -z "$REPO_CONF" ]; then REPO_CONF="$arg"
            else usage >&2; exit 2
            fi
            ;;
    esac
done
[ -n "$HOST_CONF" ] && [ -n "$REPO_CONF" ] || { usage >&2; exit 2; }

for file in "$HOST_CONF" "$REPO_CONF"; do
    [ -f "$file" ] && [ -r "$file" ] || { echo "cannot read $file" >&2; exit 2; }
done

FAILURES=0
fail() { echo "  FAIL  $1"; FAILURES=$((FAILURES + 1)); }
pass() { echo "  ok    $1"; }

conf_value() {
    local line value
    line="$(grep -E "^$1=" "$HOST_CONF" | tail -n1)"
    [ -n "$line" ] || return 0
    value="${line#*=}"
    if [[ "$value" =~ ^\"([^\"\$\`\\]*)\"$ ]]; then
        printf '%s' "${BASH_REMATCH[1]}"
    elif [[ "$value" =~ ^[^\"\'\$\`\\[:space:]]*$ ]]; then
        printf '%s' "$value"
    else
        echo "cannot parse $1 in $HOST_CONF: $value" >&2
        return 1
    fi
}

in_list() {
    case " $2 " in
        *" $1 "*) return 0 ;;
    esac
    return 1
}

echo "release config $HOST_CONF"

if cmp -s "$HOST_CONF" "$REPO_CONF"; then
    pass "equal to $REPO_CONF"
else
    fail "differs from $REPO_CONF - edit the host file and the committed copy together"
    diff -u "$REPO_CONF" "$HOST_CONF" | sed 's/^/        /'
fi

UNITS="$(conf_value UNITS)" || exit 2
REALTIME_UNITS="$(conf_value REALTIME_UNITS)" || exit 2
DRAIN_SECONDS="$(conf_value REALTIME_DRAIN_SECONDS)" || exit 2
DRAIN_INTERVAL="$(conf_value REALTIME_DRAIN_INTERVAL)" || exit 2

if [[ "$DRAIN_SECONDS" =~ ^[0-9]+$ ]]; then
    pass "REALTIME_DRAIN_SECONDS=$DRAIN_SECONDS"
else
    fail "REALTIME_DRAIN_SECONDS must be a whole number of seconds, got '${DRAIN_SECONDS}'"
fi
if [[ "$DRAIN_INTERVAL" =~ ^[0-9]+$ ]] && [ "$DRAIN_INTERVAL" -ge 1 ]; then
    pass "REALTIME_DRAIN_INTERVAL=$DRAIN_INTERVAL"
else
    fail "REALTIME_DRAIN_INTERVAL must be at least 1, got '${DRAIN_INTERVAL}'"
fi

[ -n "$REALTIME_UNITS" ] || fail "REALTIME_UNITS is empty - every unit would restart on every deploy"

URLS=()
NAMES=()
for entry in $REALTIME_UNITS; do
    unit="${entry%%=*}"
    url=""
    [ "$unit" = "$entry" ] || url="${entry#*=}"
    if [ -z "$unit" ]; then
        fail "REALTIME_UNITS entry must be <unit>=<health-url>: $entry"
        continue
    fi
    if in_list "$unit" "$UNITS"; then
        pass "$unit is in UNITS"
    else
        fail "REALTIME_UNITS names $unit, which is not in UNITS"
    fi
    if [ -z "$url" ]; then
        fail "$unit has no health URL - release.sh cannot drain it"
        continue
    fi
    NAMES+=("$unit")
    URLS+=("$url")
done

health_rooms() {
    python3 -c '
import json, sys
try:
    data = json.load(sys.stdin)
except ValueError:
    sys.exit(1)
rooms = data.get("rooms") if isinstance(data, dict) else None
if isinstance(rooms, bool) or not isinstance(rooms, int) or rooms < 0:
    sys.exit(1)
print(rooms)
'
}

if [ "$OFFLINE" = 1 ]; then
    echo "  skip  health probes (--offline)"
else
    for i in "${!URLS[@]}"; do
        unit="${NAMES[$i]}"
        url="${URLS[$i]}"
        body="$(curl -sS --max-time 5 -w '\n%{http_code}' "$url" 2>/dev/null)"
        code="${body##*$'\n'}"
        body="${body%$'\n'*}"
        if [ "$code" != "200" ]; then
            fail "$unit health $url answered HTTP ${code:-000}"
        elif rooms="$(printf '%s' "$body" | health_rooms)"; then
            pass "$unit health $url rooms=$rooms"
        else
            fail "$unit health $url has no whole-number rooms field in a JSON object"
        fi
    done
fi

echo
if [ "$FAILURES" -gt 0 ]; then
    echo "$FAILURES check(s) failed."
    exit 1
fi
echo "OK"
