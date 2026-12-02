#!/usr/bin/env bash
set -u

usage() {
    cat <<'USAGE'
usage: scripts/verify-cloudflare-only.sh [<origin-addr>] [--port=443] [--scheme=https]
                                         [--host=edugames.uz] [--admin-host=admin.edugames.uz]
                                         [--acme-token=NAME]

Checks the O-151 gate (deploy/nginx/cloudflare-only-map.conf + cloudflare-only.conf,
docs/ai/edge-policy.md -> Cloudflare-only origin).

  ranges       the geo block lists exactly the set_real_ip_from ranges of
               realip.conf, plus 127.0.0.1 and ::1, with `default 0`
  direct       with <origin-addr>: each host straight to the origin from this
               machine answers 403, also with a forged CF-Connecting-IP
  acme         /.well-known/acme-challenge/<token> is not refused; with
               --acme-token the file must answer 200
  loopback     the same request through 127.0.0.1 is not refused; a failed
               connection there is a skip (not on the origin host), never a pass

Run the direct checks from an address that is neither loopback nor Cloudflare.
--admin-host= (empty) skips the admin host.

Exit 0 = every executed check holds. Exit 1 = at least one does not.
Exit 2 = usage error, or the origin did not answer at all.
USAGE
}

ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
REALIP_CONF="$ROOT/deploy/nginx/realip.conf"
MAP_CONF="$ROOT/deploy/nginx/cloudflare-only-map.conf"
GATE_CONF="$ROOT/deploy/nginx/cloudflare-only.conf"

ADDR_IN=""
PORT=443
SCHEME="https"
HOST="edugames.uz"
ADMIN="admin.edugames.uz"
TOKEN=""
for arg in "$@"; do
    case "$arg" in
        --port=*) PORT="${arg#--port=}" ;;
        --scheme=*) SCHEME="${arg#--scheme=}" ;;
        --host=*) HOST="${arg#--host=}" ;;
        --admin-host=*) ADMIN="${arg#--admin-host=}" ;;
        --acme-token=*) TOKEN="${arg#--acme-token=}" ;;
        -h|--help) usage; exit 0 ;;
        -*) usage >&2; exit 2 ;;
        *) ADDR_IN="$arg" ;;
    esac
done

case "$SCHEME" in http|https) ;; *) usage >&2; exit 2 ;; esac

FAILURES=0
fail() { echo "  FAIL  $1"; FAILURES=$((FAILURES + 1)); }
pass() { echo "  ok    $1"; }
skip() { echo "  skip  $1"; }

for f in "$REALIP_CONF" "$MAP_CONF" "$GATE_CONF"; do
    [ -f "$f" ] || { echo "missing $f — run this from a checkout" >&2; exit 2; }
done

echo "1. committed ranges"

REALIP_RANGES="$(sed -n 's/^[[:space:]]*set_real_ip_from[[:space:]]*\([^;]*\);.*/\1/p' "$REALIP_CONF" | sort)"
GEO_BODY="$(sed -n '/^geo[[:space:]].*\$edugames_cloudflare_peer[[:space:]]*{/,/^}/p' "$MAP_CONF")"
GEO_RANGES="$(printf '%s\n' "$GEO_BODY" | sed -n 's/^[[:space:]]*\([0-9A-Fa-f:.]*\/[0-9]*\)[[:space:]]\{1,\}1;.*/\1/p' | sort)"

if [ -z "$REALIP_RANGES" ] || [ -z "$GEO_BODY" ]; then
    fail "could not read the ranges from realip.conf or the geo block of cloudflare-only-map.conf"
elif [ "$REALIP_RANGES" = "$GEO_RANGES" ]; then
    pass "geo ranges equal realip.conf ($(printf '%s\n' "$REALIP_RANGES" | wc -l | tr -d ' ') ranges)"
else
    fail "geo ranges differ from realip.conf (< realip.conf, > cloudflare-only-map.conf):"
    diff <(printf '%s\n' "$REALIP_RANGES") <(printf '%s\n' "$GEO_RANGES") | grep '^[<>]' | sed 's/^/        /'
fi

for entry in 'default 0;' '127.0.0.1 1;' '::1 1;'; do
    if printf '%s\n' "$GEO_BODY" | grep -qE "^[[:space:]]*${entry//./\\.}[[:space:]]*$"; then
        pass "geo carries \`$entry\`"
    else
        fail "geo lacks \`$entry\`"
    fi
done

if grep -qE '^[[:space:]]*geo[[:space:]]+\$realip_remote_addr[[:space:]]+\$edugames_cloudflare_peer' "$MAP_CONF"; then
    pass "geo is keyed on \$realip_remote_addr, the peer before the real-ip rewrite"
else
    fail "geo is not keyed on \$realip_remote_addr; \$remote_addr is the visitor once realip.conf runs"
fi

if grep -qE '^[[:space:]]*return[[:space:]]+403;' "$GATE_CONF"; then
    pass "cloudflare-only.conf returns 403"
else
    fail "cloudflare-only.conf has no return 403"
fi

if [ -z "$ADDR_IN" ]; then
    echo
    echo "2. direct requests"
    skip "no <origin-addr> given; nothing was sent"
else
    case "$ADDR_IN" in
        127.*|::1|localhost) echo "<origin-addr> must not be loopback; loopback is allowed by design" >&2; exit 2 ;;
        *:*) ADDR="[$ADDR_IN]" ;;
        *) ADDR="$ADDR_IN" ;;
    esac

    code_of() {
        local host="$1" addr="$2" path="$3"
        shift 3
        local code
        code="$(curl -sk -o /dev/null --max-time 10 -w '%{http_code}' \
            --resolve "$host:$PORT:$addr" "$@" "$SCHEME://$host:$PORT$path" 2>/dev/null)"
        printf '%s' "${code:-000}"
    }

    ACME_PATH="/.well-known/acme-challenge/${TOKEN:-edugames-origin-probe}"
    ACME_EXPECT="anything but 403"
    [ -n "$TOKEN" ] && ACME_EXPECT="200"
    HOSTS="$HOST"
    [ -n "$ADMIN" ] && HOSTS="$HOST $ADMIN"
    ANSWERED=0

    for h in $HOSTS; do
        echo
        echo "2. $h straight to $ADDR:$PORT ($SCHEME)"

        code="$(code_of "$h" "$ADDR" /)"
        [ "$code" != "000" ] && ANSWERED=1
        if [ "$code" = "403" ]; then
            pass "direct: / answered 403"
        else
            fail "direct: / answered $code; expected 403"
        fi

        code="$(code_of "$h" "$ADDR" / -H 'CF-Connecting-IP: 173.245.48.1' -H 'X-Forwarded-For: 173.245.48.1')"
        if [ "$code" = "403" ]; then
            pass "forged CF-Connecting-IP: / answered 403"
        else
            fail "forged CF-Connecting-IP: / answered $code; expected 403"
        fi

        code="$(code_of "$h" "$ADDR" "$ACME_PATH")"
        if [ -n "$TOKEN" ] && [ "$code" = "200" ]; then
            pass "acme: $ACME_PATH answered 200"
        elif [ -z "$TOKEN" ] && [ "$code" != "403" ] && [ "$code" != "000" ]; then
            pass "acme: $ACME_PATH answered $code, not refused"
        else
            fail "acme: $ACME_PATH answered $code; expected $ACME_EXPECT"
        fi

        code="$(code_of "$h" 127.0.0.1 /)"
        if [ "$code" = "000" ]; then
            skip "loopback: no answer on 127.0.0.1:$PORT (not the origin host?)"
        elif [ "$code" = "403" ]; then
            fail "loopback: / answered 403; local health and smoke checks would be refused"
        else
            pass "loopback: / answered $code"
        fi
    done

    if [ "$ANSWERED" = 0 ]; then
        echo "the origin never answered on $ADDR:$PORT; nothing checked" >&2
        exit 2
    fi
fi

echo
if [ "$FAILURES" -gt 0 ]; then
    echo "$FAILURES check(s) failed."
    exit 1
fi

echo "All executed checks passed; every 'skip' above was NOT verified."
