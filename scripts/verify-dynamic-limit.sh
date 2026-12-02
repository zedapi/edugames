#!/usr/bin/env bash
set -u

usage() {
    cat <<'USAGE'
usage: scripts/verify-dynamic-limit.sh <base-url> [--host=<name>] [--asset=<path>] [--burst=<n>]

Fires <n> parallel requests from one client at a static asset and at a dynamic
path. deploy/nginx/dynamic-limit*.conf must let every asset request through
(no 429) while the dynamic burst is still refused with 429.

Exit 0 = both hold. Exit 1 = either does not.
USAGE
}

BASE=""
HOST=""
ASSET="/favicon.ico"
BURST=150
for arg in "$@"; do
    case "$arg" in
        --host=*) HOST="${arg#--host=}" ;;
        --asset=*) ASSET="${arg#--asset=}" ;;
        --burst=*) BURST="${arg#--burst=}" ;;
        -h|--help) usage; exit 0 ;;
        *) BASE="${arg%/}" ;;
    esac
done
[ -n "$BASE" ] || { usage >&2; exit 1; }

burst() {
    local path="$1"
    local -a args=(-sk -o /dev/null --max-time 15 -w '%{http_code}\n')
    [ -z "$HOST" ] || args+=(-H "Host: $HOST")
    seq "$BURST" | xargs -P 30 -I{} curl "${args[@]}" "$BASE$path?n={}" 2>/dev/null | sort | uniq -c | tr '\n' ' '
}

FAILURES=0
static_codes="$(burst "$ASSET")"
sleep 4
dynamic_codes="$(burst /verify-dynamic-limit)"

if grep -qE '(^| )429$|[0-9]+ 429 ' <<< "$static_codes "; then
    echo "  FAIL  static $ASSET throttled: $static_codes"
    FAILURES=$((FAILURES + 1))
else
    echo "  ok    static $ASSET never throttled: $static_codes"
fi

if grep -qE '[0-9]+ 429' <<< "$dynamic_codes"; then
    echo "  ok    dynamic burst throttled: $dynamic_codes"
else
    echo "  FAIL  dynamic burst never throttled: $dynamic_codes"
    FAILURES=$((FAILURES + 1))
fi

[ "$FAILURES" -eq 0 ] && echo "Rate limit spares static assets and still bites dynamic paths." && exit 0
echo "$FAILURES rate-limit check(s) failed."
exit 1
