#!/usr/bin/env sh
# Verify that each security header a response carries is sent once, by one layer
# (deploy/nginx/security-headers.conf, docs/ai/edge-policy.md).
#
#   scripts/verify-security-headers.sh https://edugames.uz
#
# Run after every nginx reload and after a certificate renewal, which rewrites
# aaPanel's SSL block and can restore the weak Strict-Transport-Security line.
#
# Four things are checked, and each has been live before:
#   1. A dynamic response carries exactly one X-Frame-Options and one
#      X-Content-Type-Options. Two means the application copy reached the client
#      and `fastcgi_hide_header` is missing from the vhost.
#   2. Those single values are still SAMEORIGIN and nosniff.
#   3. A dynamic response carries exactly one Strict-Transport-Security, and it
#      is the application's `includeSubDomains; preload` value. A second line
#      means aaPanel's template is back; a bare `max-age=` alone means the
#      application header is being hidden or is no longer sent.
#   4. A static asset still carries nosniff, which its own location declares
#      because nginx inherits `add_header` only where none is declared.
#   5. A response nginx answers without PHP — the `www` 301 and the `deny.conf`
#      404 over `/.git/config` — carries all three. They did before the
#      application's copies were hidden, and the hide alone would have taken them
#      away. A 404 from the front controller is a PHP response and proves nothing
#      here.

set -eu

HOST="${1:-}"

if [ -z "$HOST" ]; then
    echo "usage: $0 https://<host>" >&2
    exit 2
fi

HOST="${HOST%/}"
FAILURES=0

fail() {
    echo "  FAIL  $1"
    FAILURES=$((FAILURES + 1))
}

pass() {
    echo "  ok    $1"
}

HEADERS_FILE="$(mktemp)"
trap 'rm -f "$HEADERS_FILE"' EXIT

if ! curl -sI -m 20 "$HOST/uz" >"$HEADERS_FILE"; then
    echo "  FAIL  $HOST/uz is unreachable" >&2
    exit 1
fi

count_header() {
    grep -ic "^$1:" "$HEADERS_FILE" || true
}

value_of() {
    grep -i "^$1:" "$HEADERS_FILE" | head -n 1 | cut -d: -f2- | tr -d '\r' | sed 's/^ *//'
}

echo "dynamic response"

for HEADER in X-Frame-Options X-Content-Type-Options Strict-Transport-Security; do
    COUNT="$(count_header "$HEADER")"

    if [ "$COUNT" = "1" ]; then
        pass "$HEADER sent once"
    else
        fail "$HEADER sent $COUNT time(s); exactly one layer owns it"
    fi
done

FRAME="$(value_of X-Frame-Options)"
NOSNIFF="$(value_of X-Content-Type-Options)"
HSTS="$(value_of Strict-Transport-Security)"

[ "$FRAME" = "SAMEORIGIN" ] && pass "X-Frame-Options: $FRAME" || fail "X-Frame-Options is '$FRAME'; expected SAMEORIGIN"
[ "$NOSNIFF" = "nosniff" ] && pass "X-Content-Type-Options: $NOSNIFF" || fail "X-Content-Type-Options is '$NOSNIFF'; expected nosniff"

case "$HSTS" in
    *includeSubDomains*preload*)
        pass "Strict-Transport-Security: $HSTS"
        ;;
    *)
        fail "Strict-Transport-Security is '$HSTS'; expected the application value with includeSubDomains and preload"
        ;;
esac

echo "static asset"

ASSET_PATH="$(curl -s -m 20 "$HOST/uz" | grep -o '/build/assets/app-[A-Za-z0-9_-]*\.css' | head -n 1)"

if [ -z "$ASSET_PATH" ]; then
    fail "no /build/assets/app-*.css reference found on $HOST/uz"
else
    ASSET_NOSNIFF="$(curl -sI -m 20 "$HOST$ASSET_PATH" | grep -ic '^x-content-type-options: *nosniff' || true)"

    if [ "$ASSET_NOSNIFF" = "1" ]; then
        pass "$ASSET_PATH carries nosniff once"
    else
        fail "$ASSET_PATH carries nosniff $ASSET_NOSNIFF time(s); cache.conf declares it per location"
    fi
fi

echo "responses nginx answers without PHP"

APEX_HOST="${HOST#https://}"
APEX_HOST="${APEX_HOST#http://}"

check_nginx_only() {
    LABEL="$1"
    URL="$2"
    WANT_STATUS="$3"
    OUT="$(curl -sI -m 20 "$URL" || true)"
    STATUS="$(printf '%s' "$OUT" | head -n 1 | tr -d '\r')"

    if [ -z "$STATUS" ]; then
        echo "  skip  $LABEL — $URL does not answer on this host"
        return
    fi

    case "$STATUS" in
        *"$WANT_STATUS"*) ;;
        *) fail "$LABEL answered '$STATUS'; expected $WANT_STATUS"; return ;;
    esac

    for HEADER in X-Frame-Options X-Content-Type-Options Strict-Transport-Security; do
        COUNT="$(printf '%s' "$OUT" | grep -ic "^$HEADER:" || true)"

        if [ "$COUNT" = "1" ]; then
            pass "$LABEL carries $HEADER once"
        else
            fail "$LABEL carries $HEADER $COUNT time(s)"
        fi
    done
}

check_nginx_only "the www 301" "https://www.${APEX_HOST}/uz" 301
check_nginx_only "the deny.conf 404" "$HOST/.git/config" 404

if [ "$FAILURES" -eq 0 ]; then
    echo "OK"
    exit 0
fi

echo "$FAILURES check(s) failed" >&2
exit 1
