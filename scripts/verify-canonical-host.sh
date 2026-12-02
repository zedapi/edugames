#!/usr/bin/env sh
# Verify the deployed canonical-host and robots policy (docs/ai/edge-policy.md).
#
#   scripts/verify-canonical-host.sh https://edugames.uz
#
# Run after every release and after any nginx or Cloudflare change. Exit 0 = the
# policy is live.
#
# Five things are checked, and each has failed silently before:
#   1. `www` 301s to the apex, keeping the path. A 200 means every page exists
#      on two hosts and the crawl is paid twice.
#   1a. A legacy `/game/<slug>/` URL reaches its game in one 301, not two
#      (deploy/nginx/canonical-path.conf must not strip the slash first).
#   2. The served robots.txt still carries the origin file's rules. Cloudflare
#      prepends a managed block, so what ships from `public/robots.txt` is only
#      the tail of what a crawler reads.
#   3. At least one Sitemap line exists and every one resolves with a non-empty
#      200. A declaration that 404s is a dead end a crawler retries; a missing
#      declaration means the sitemap is never discovered at all.
#   4. Every <loc> in those sitemaps (and in the child sitemaps a sitemap index
#      lists) starts with https://<apex>/. APP_URL set to www or to http emits
#      every entry on a host that check 1 then 301s, and the checks above stay
#      green while the crawl is paid twice.

set -eu

HOST="${1:-}"

if [ -z "$HOST" ]; then
    echo "usage: $0 https://<host>" >&2
    exit 2
fi

HOST="${HOST%/}"
APEX_HOST="${HOST#https://}"
APEX_HOST="${APEX_HOST#http://}"
FAILURES=0

fail() {
    echo "  FAIL  $1"
    FAILURES=$((FAILURES + 1))
}

pass() {
    echo "  ok    $1"
}

echo "canonical host"

WWW_URL="https://www.${APEX_HOST}/pricing"
STATUS="$(curl -s -o /dev/null -m 20 -w '%{http_code}' "$WWW_URL" || echo 000)"
TARGET="$(curl -s -o /dev/null -m 20 -w '%{redirect_url}' "$WWW_URL" || echo '')"

if [ "$STATUS" = "301" ] && [ "$TARGET" = "https://${APEX_HOST}/pricing" ]; then
    pass "www 301 -> $TARGET"
else
    fail "www answered $STATUS (redirect_url='$TARGET'); expected 301 to https://${APEX_HOST}/pricing"
fi

echo "legacy /game/ trailing slash"

LEGACY_URL="${HOST}/game/flags/"
STATUS="$(curl -s -o /dev/null -m 20 -w '%{http_code}' "$LEGACY_URL" || echo 000)"
TARGET="$(curl -s -o /dev/null -m 20 -w '%{redirect_url}' "$LEGACY_URL" || echo '')"

if [ "$STATUS" = "301" ] && [ "$TARGET" = "${HOST}/uz/games/flags" ]; then
    pass "/game/flags/ 301 -> $TARGET in one hop"
else
    fail "/game/flags/ answered $STATUS (redirect_url='$TARGET'); expected one 301 to ${HOST}/uz/games/flags"
fi

echo "robots.txt"

ROBOTS="$(curl -s -m 20 "$HOST/robots.txt" || echo '')"

if [ -z "$ROBOTS" ]; then
    fail "robots.txt is empty or unreachable"
else
    for RULE in 'Disallow: /api/' 'Disallow: /*/api/'; do
        if printf '%s\n' "$ROBOTS" | grep -qF "$RULE"; then
            pass "carries '$RULE'"
        else
            fail "missing '$RULE' — the origin file is not being served"
        fi
    done

    SITEMAPS="$(printf '%s\n' "$ROBOTS" | grep -i '^Sitemap:' | sed 's/^[Ss]itemap:[[:space:]]*//' | tr -d '\r')"

    # An undeclared sitemap must fail loudly: a robots.txt with no Sitemap
    # line means crawlers never discover it, which is the exact drift this
    # script exists to catch, and a zero-iteration loop would report nothing.
    if [ -z "$SITEMAPS" ]; then
        fail "robots.txt declares no 'Sitemap:' line — the sitemap is not discoverable"
    else
        printf '%s\n' "$SITEMAPS" | while IFS= read -r URL; do
            RESP="$(curl -s -o /dev/null -m 30 -w '%{http_code} %{size_download}' "$URL" || echo '000 0')"
            CODE="${RESP%% *}"
            SIZE="${RESP##* }"

            if [ "$CODE" = "200" ] && [ "$SIZE" != "0" ]; then
                echo "  ok    sitemap $URL"
            else
                echo "  FAIL  sitemap $URL answered $CODE with $SIZE bytes"
            fi
        done

        # The loop above runs in a subshell, so its failures cannot increment
        # FAILURES. Re-check the count here, where the result is still visible.
        DEAD="$(printf '%s\n' "$SITEMAPS" | while IFS= read -r URL; do
            RESP="$(curl -s -o /dev/null -m 30 -w '%{http_code} %{size_download}' "$URL" || echo '000 0')"
            [ "${RESP%% *}" = "200" ] && [ "${RESP##* }" != "0" ] || echo x
        done | wc -l | tr -d ' ')"

        if [ "$DEAD" != "0" ]; then
            FAILURES=$((FAILURES + DEAD))
        fi

        echo "sitemap <loc> hosts"

        APEX_RE="$(printf '%s' "$APEX_HOST" | sed 's/\./\\./g')"
        ALL_LOCS=""

        for URL in $SITEMAPS; do
            BODY="$(curl -s -m 30 "$URL" | tr -d '\r' || echo '')"
            LOCS="$(printf '%s\n' "$BODY" | grep -o '<loc>[^<]*</loc>' | sed 's#<loc>##; s#</loc>##' || true)"
            ALL_LOCS="$ALL_LOCS
$LOCS"

            # A sitemap index lists child sitemaps: their own <loc> lines are
            # checked too, so a wrong host inside a child is not hidden by a
            # correct index.
            case "$BODY" in
                *'<sitemapindex'*)
                    for CHILD in $LOCS; do
                        ALL_LOCS="$ALL_LOCS
$(curl -s -m 30 "$CHILD" | tr -d '\r' | grep -o '<loc>[^<]*</loc>' | sed 's#<loc>##; s#</loc>##' || true)"
                    done
                    ;;
            esac
        done

        LOC_TOTAL="$(printf '%s\n' "$ALL_LOCS" | grep -c '.' || true)"
        LOC_BAD="$(printf '%s\n' "$ALL_LOCS" | grep '.' | grep -vc "^https://${APEX_RE}/" || true)"

        if [ "$LOC_TOTAL" = "0" ]; then
            fail "no <loc> entries in the declared sitemap(s) — nothing is being submitted"
        elif [ "$LOC_BAD" != "0" ]; then
            fail "$LOC_BAD of $LOC_TOTAL <loc> entries are not on https://${APEX_HOST}/ — APP_URL points at another host or scheme:"
            printf '%s\n' "$ALL_LOCS" | grep '.' | grep -v "^https://${APEX_RE}/" | head -n 5 | sed 's/^/        /'
        else
            pass "all $LOC_TOTAL <loc> entries are on https://${APEX_HOST}/"
        fi
    fi
fi

if [ "$FAILURES" -eq 0 ]; then
    echo "OK"
    exit 0
fi

echo "$FAILURES check(s) failed" >&2
exit 1
