#!/usr/bin/env bash
set -u

usage() {
    cat <<'USAGE'
usage: scripts/verify-dynamic-limit.sh <base-url> [--host=<name>] [--asset=<path>] [--burst=<n>]

Fires <n> parallel requests from one client at paths nginx answers from disk and
at paths PHP answers, some of which end in a static suffix.
deploy/nginx/dynamic-limit*.conf must let every disk request through (no 429)
while each burst at PHP is still refused with 429.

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

RUN="$$-$(date +%s)"

burst() {
    local path="$1"
    local -a args=(-sk -o /dev/null --max-time 15 -w '%{http_code}\n')
    [ -z "$HOST" ] || args+=(-H "Host: $HOST")
    seq "$BURST" | xargs -P 30 -I{} curl "${args[@]}" "$BASE$path?n=$RUN-{}" 2>/dev/null | sort | uniq -c | tr '\n' ' '
}

FAILURES=0

for path in "$ASSET" /build/verify-dynamic-limit.js /assets/verify-dynamic-limit.css /verify-dynamic-limit.png; do
    codes="$(burst "$path")"
    if grep -qE '[0-9]+ 429' <<< "$codes"; then
        echo "  FAIL  static $path throttled: $codes"
        FAILURES=$((FAILURES + 1))
    elif grep -qE '[0-9]+ 000' <<< "$codes"; then
        echo "  FAIL  static $path not answered: $codes"
        FAILURES=$((FAILURES + 1))
    else
        echo "  ok    static $path never throttled: $codes"
    fi
done

for path in /verify-dynamic-limit /verify-dynamic-limit.js /verify-dynamic-limit.css \
    /avatar/verify-dynamic-limit.png /livewire-verify/dynamic-limit.min.js /index.php/verify-dynamic-limit.png; do
    codes="$(burst "$path")"
    if grep -qE '[0-9]+ 429' <<< "$codes"; then
        echo "  ok    dynamic $path throttled: $codes"
    else
        echo "  FAIL  dynamic $path never throttled: $codes"
        FAILURES=$((FAILURES + 1))
    fi
    sleep 4
done

[ "$FAILURES" -eq 0 ] && echo "Rate limit spares static assets and still bites dynamic paths." && exit 0
echo "$FAILURES rate-limit check(s) failed."
exit 1
