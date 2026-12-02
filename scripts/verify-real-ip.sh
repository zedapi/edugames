#!/usr/bin/env sh
# Verify the Cloudflare real-client-IP contract (SEC-04).
#
#   scripts/verify-real-ip.sh                       # both checks, default log path
#   scripts/verify-real-ip.sh /www/wwwlogs/admin.edugames.uz.log
#
# THIS SCRIPT ONLY WORKS ON THE ORIGIN HOST. Neither half is observable from
# outside: `nginx -T` needs the running configuration and the access log needs
# the disk. There is no HTTP probe that proves the rewrite happened, because a
# correct and a broken configuration return byte-identical responses — that
# invisibility is the finding.
#
# Check 1 (configuration). The live `nginx -T` output must carry every
# `set_real_ip_from` range that deploy/nginx/realip.conf commits, plus
# `real_ip_header CF-Connecting-IP` and `real_ip_recursive on`. Comparing
# against the committed file rather than a hardcoded count is what catches a
# partial include and a stale range list.
#
# Check 2 (evidence). No client address in the recent access log may fall inside
# a Cloudflare range. If one does, nginx is logging the edge, so `REMOTE_ADDR`
# reaching PHP-FPM is an edge address too: every IP-keyed rate limiter, the
# webhook allowlists and every stored login IP are then wrong.
#
# Assumptions this check makes about the log, stated rather than detected:
#   - the format is combined-like, so the client address is field 1;
#   - only the first 32 bits of an IPv6 address are compared, which is exact for
#     every committed range (all are /29 or /32) and would need widening if
#     Cloudflare ever published one longer than /32.
#
# A `skip` line means the check did NOT run. It is not a pass.

set -eu

ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
REALIP_CONF="$ROOT/deploy/nginx/realip.conf"
# nginx on this host writes to /www/wwwlogs, not /var/log/nginx, which does not
# exist here: the old default made check 2 `skip` every time it ran.
ACCESS_LOG="${1:-/www/wwwlogs/edugames.uz.log}"
LOG_LINES=2000

FAILURES=0

fail() {
    echo "  FAIL  $1"
    FAILURES=$((FAILURES + 1))
}

pass() {
    echo "  ok    $1"
}

skip() {
    echo "  skip  $1"
}

if [ ! -f "$REALIP_CONF" ]; then
    echo "missing $REALIP_CONF — run this from a checkout" >&2
    exit 2
fi

RANGES="$(sed -n 's/^[[:space:]]*set_real_ip_from[[:space:]]*\([^;]*\);.*/\1/p' "$REALIP_CONF")"

if [ -z "$RANGES" ]; then
    echo "no set_real_ip_from ranges found in $REALIP_CONF" >&2
    exit 2
fi

echo "committed ranges: $(printf '%s\n' "$RANGES" | wc -l | tr -d ' ')"
echo
echo "1. live nginx configuration"

if ! command -v nginx >/dev/null 2>&1; then
    skip "nginx not on PATH — run this on the origin host"
elif ! LIVE="$(nginx -T 2>/dev/null)"; then
    skip "nginx -T failed (needs root on most hosts)"
else
    missing=0
    for range in $RANGES; do
        if ! printf '%s\n' "$LIVE" | grep -qF "set_real_ip_from $range;"; then
            fail "range not in live config: $range"
            missing=$((missing + 1))
        fi
    done
    [ "$missing" -eq 0 ] && pass "all committed set_real_ip_from ranges are live"

    if printf '%s\n' "$LIVE" | grep -qiE '^[[:space:]]*real_ip_header[[:space:]]+CF-Connecting-IP;'; then
        pass "real_ip_header CF-Connecting-IP"
    else
        fail "real_ip_header CF-Connecting-IP absent — REMOTE_ADDR is the edge address"
    fi

    if printf '%s\n' "$LIVE" | grep -qiE '^[[:space:]]*real_ip_recursive[[:space:]]+on;'; then
        pass "real_ip_recursive on"
    else
        fail "real_ip_recursive on absent"
    fi
fi

echo
echo "2. access log clients (last $LOG_LINES lines of $ACCESS_LOG)"

if [ ! -r "$ACCESS_LOG" ]; then
    skip "not readable: $ACCESS_LOG — pass the path as \$1, or run as a user that can read it"
else
    RANGES_FLAT="$(printf '%s' "$RANGES" | tr '\n' ' ')"

    OFFENDERS="$(
        tail -n "$LOG_LINES" "$ACCESS_LOG" \
        | awk -v ranges="$RANGES_FLAT" '
            function hex2int(s,   i, c, v) {
                v = 0
                s = tolower(s)
                for (i = 1; i <= length(s); i++) {
                    c = index("0123456789abcdef", substr(s, i, 1)) - 1
                    if (c < 0) return -1
                    v = v * 16 + c
                }
                return v
            }
            function ip2int(ip,   p) {
                split(ip, p, ".")
                return (p[1] * 16777216) + (p[2] * 65536) + (p[3] * 256) + p[4]
            }
            function v6head(ip,   h) {
                split(ip, h, ":")
                return hex2int(h[1]) * 65536 + hex2int(h[2])
            }
            BEGIN {
                n = split(ranges, r, " ")
                v4 = 0; v6 = 0
                for (i = 1; i <= n; i++) {
                    if (r[i] == "") continue
                    split(r[i], c, "/")
                    if (index(c[1], ":") > 0) {
                        v6++
                        v6base[v6] = v6head(c[1])
                        v6size[v6] = ((c[2] + 0) >= 32) ? 1 : 2 ^ (32 - c[2])
                    } else {
                        v4++
                        v4base[v4] = ip2int(c[1])
                        v4size[v4] = 2 ^ (32 - c[2])
                    }
                }
            }
            {
                ip = $1
                if (ip == "" || ip == "-") next
                if (index(ip, ":") > 0) {
                    val = v6head(ip)
                    if (val < 0) next
                    for (i = 1; i <= v6; i++) {
                        if (val >= v6base[i] && val < v6base[i] + v6size[i]) { print ip; next }
                    }
                    next
                }
                if (ip !~ /^[0-9]+\.[0-9]+\.[0-9]+\.[0-9]+$/) next
                val = ip2int(ip)
                for (i = 1; i <= v4; i++) {
                    if (val >= v4base[i] && val < v4base[i] + v4size[i]) { print ip; next }
                }
            }
        ' | sort -u
    )"

    if [ -n "$OFFENDERS" ]; then
        fail "client addresses inside Cloudflare ranges — nginx is logging the edge:"
        printf '%s\n' "$OFFENDERS" | head -n 10 | sed 's/^/        /'
    else
        pass "no client address in the last $LOG_LINES lines falls in a Cloudflare range"
    fi
fi

echo
if [ "$FAILURES" -gt 0 ]; then
    echo "$FAILURES check(s) failed."
    exit 1
fi

echo "All executed checks passed; every 'skip' above was NOT verified."
