#!/usr/bin/env sh
# Verify the deployed static asset cache policy (docs/ai/static-asset-caching.md)
# and the three nginx snippets that must answer before the front controller.
#
#   scripts/verify-cache-headers.sh https://edugames.uz
#
# Run after every release and after any nginx change. Exit 0 = policy is live.
#
# Cache checks, per URL: the expected Cache-Control, a revalidator (ETag or
# Last-Modified), and the absence of Set-Cookie. Set-Cookie is the one that
# silently kills the whole strategy: Cloudflare never caches a response that
# carries one, however generous the Cache-Control is.
#
# Compression checks, per URL: Content-Encoding and Vary on a text response,
# and the absence of Content-Encoding on an already-compressed .mp4. Cloudflare
# compresses cached hits itself, so only an origin request can see this policy.
#
# Status checks, per URL: the expected HTTP status and, again, no Set-Cookie.
# They prove cache.conf's static catch-all, deny.conf and canonical-path.conf
# are included and in the right order. What this script CANNOT see is the
# real-client-IP rewrite — a correct and a broken realip.conf return identical
# responses. That half runs on the host: scripts/verify-real-ip.sh.

set -eu

HOST="${1:-}"

if [ -z "$HOST" ]; then
    echo "usage: $0 https://<host>" >&2
    exit 2
fi

HOST="${HOST%/}"
ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
FAILURES=0
CHECKS=0

fail() {
    echo "  FAIL  $1"
    FAILURES=$((FAILURES + 1))
}

pass() {
    echo "  ok    $1"
}

# $1 path, $2 expected Cache-Control substring, $3 "revalidator" | "no-revalidator",
# $4 expected Content-Type prefix or "-"
check() {
    path="$1"
    expected="$2"
    revalidator="${3:-revalidator}"
    type="${4:--}"
    url="${HOST}${path}"
    CHECKS=$((CHECKS + 1))

    echo "$url"

    if ! headers="$(curl -fsSI --max-time 20 "$url" 2>&1)"; then
        fail "unreachable: $headers"
        return
    fi

    lowered="$(printf '%s' "$headers" | tr 'A-Z' 'a-z')"

    case "$lowered" in
        *"cache-control: $expected"*) pass "cache-control: $expected" ;;
        *)
            actual="$(printf '%s\n' "$lowered" | grep -i '^cache-control:' || true)"
            fail "cache-control expected '$expected', got '${actual:-<none>}'"
            ;;
    esac

    case "$lowered" in
        *set-cookie:*) fail "Set-Cookie present — Cloudflare will not cache this response" ;;
        *) pass "no Set-Cookie" ;;
    esac

    if [ "$revalidator" = "revalidator" ]; then
        case "$lowered" in
            *etag:*|*last-modified:*) pass "revalidator present" ;;
            *) fail "neither ETag nor Last-Modified — no 304 responses possible" ;;
        esac
    fi

    if [ "$type" != "-" ]; then
        case "$lowered" in
            *"content-type: $type"*) pass "content-type: $type" ;;
            *)
                actual="$(printf '%s\n' "$lowered" | grep '^content-type:' || true)"
                fail "content-type expected '$type', got '${actual:-<none>}'"
                ;;
        esac
    fi
}

# $1 path, $2 "compressed" | "identity" — the gzip.conf half of the policy.
#
# Compression is observable only on a real GET: HEAD has no body for nginx's
# gzip filter to act on. `/` redirects to the locale home, so follow redirects
# and read the LAST header block. Cloudflare compresses cached hits by itself,
# which is exactly why this has to be checked at the origin: at the edge a
# missing origin policy looks identical to a working one.
check_gzip() {
    path="$1"
    mode="$2"
    url="${HOST}${path}"
    CHECKS=$((CHECKS + 1))

    echo "$url  (Accept-Encoding: gzip)"

    if ! response="$(curl -fsSL -o /dev/null -D - -H 'Accept-Encoding: gzip' --max-time 20 "$url" 2>&1)"; then
        fail "unreachable: $response"
        return
    fi

    lowered="$(printf '%s\n' "$response" | tr 'A-Z' 'a-z' | awk 'index($0, "http/") == 1 { buf = "" } { buf = buf $0 "\n" } END { printf "%s", buf }')"
    encoding="$(printf '%s\n' "$lowered" | grep '^content-encoding:' || true)"
    vary="$(printf '%s\n' "$lowered" | grep '^vary:' || true)"

    if [ "$mode" = "identity" ]; then
        case "$encoding" in
            '') pass "no Content-Encoding — already-compressed bytes are left alone" ;;
            *) fail "Content-Encoding on already-compressed bytes — remove that type from gzip_types" ;;
        esac
        return
    fi

    case "$encoding" in
        *gzip*) pass "content-encoding: gzip" ;;
        *) fail "expected gzip — gzip.conf is not included, or this Content-Type is not in gzip_types" ;;
    esac

    case "$vary" in
        *accept-encoding*) pass "vary: accept-encoding" ;;
        *) fail "Vary: Accept-Encoding absent — a shared cache can hand the gzipped body to a client that did not ask for it" ;;
    esac
}

# $1 path, $2 expected HTTP status, $3 what a wrong status means.
#
# These prove the three snippets that answer BEFORE the front controller are
# live: cache.conf's static catch-all, deny.conf and canonical-path.conf. The
# real-IP contract is NOT observable over HTTP — that half needs
# scripts/verify-real-ip.sh on the host.
#
# Two discriminators separate "nginx answered" from "the front controller
# answered with the same status", because the status alone does not:
#   - Set-Cookie. The `web` group attaches a session and a locale cookie, so
#     three of them on a 404 means PHP booted and wrote a `sessions` row.
#   - Body size on a 404. The branded error page is ~36 KB; nginx's own 404 is a
#     few hundred bytes. A 404 measured in tens of kilobytes came from PHP even
#     when no cookie is attached, which is the case for `/.well-known/` paths.
PHP_404_BODY_FLOOR=8192

check_status() {
    path="$1"
    expected="$2"
    meaning="$3"
    url="${HOST}${path}"
    CHECKS=$((CHECKS + 1))

    echo "$url"

    if ! response="$(curl -sS -o /dev/null -D - -w '\nEDUGAMES_METRICS %{http_code} %{size_download}\n' --max-time 20 "$url" 2>&1)"; then
        fail "unreachable: $response"
        return
    fi

    metrics="$(printf '%s\n' "$response" | grep '^EDUGAMES_METRICS ')"
    status="$(printf '%s\n' "$metrics" | awk '{ print $2 }')"
    size="$(printf '%s\n' "$metrics" | awk '{ print $3 }')"
    lowered="$(printf '%s' "$response" | tr 'A-Z' 'a-z')"

    if [ "$status" = "$expected" ]; then
        pass "HTTP $expected"
    else
        fail "expected HTTP $expected, got ${status:-<none>} — $meaning"
    fi

    case "$lowered" in
        *set-cookie:*) fail "Set-Cookie present — this reached PHP, and every hit writes a sessions row" ;;
        *) pass "no Set-Cookie" ;;
    esac

    if [ "$expected" = "404" ] && [ "$status" = "404" ]; then
        if [ "${size:-0}" -le "$PHP_404_BODY_FLOOR" ]; then
            pass "404 body ${size} B — answered from disk, not by the front controller"
        else
            fail "404 body ${size} B — that is the branded PHP error page; $meaning"
        fi
    fi
}

# $1 path, $2 expected HTTP status. The response must carry no cacheable
# `Cache-Control` from cache.conf.
#
# Why: every `add_header Cache-Control` in cache.conf used to end in `always`,
# which attaches the header to a refusal and a 404 as well as to the file. A
# client that fetched an asset while the origin was refusing — the staging
# password gate, a half-finished deploy — stored that refusal under
# `max-age=31536000, immutable` and kept serving it for a year, with no reload
# short of Ctrl+Shift+R able to clear it. Measured on lara.edugames.uz on
# 2026-12-09. A missing asset is the observable case: it must answer 404 with no
# `max-age` of its own.
check_error_uncacheable() {
    path="$1"
    expected="$2"
    url="${HOST}${path}"
    CHECKS=$((CHECKS + 1))

    echo "$url"

    if ! response="$(curl -sS -o /dev/null -D - -w '\nEDUGAMES_METRICS %{http_code}\n' --max-time 20 "$url" 2>&1)"; then
        fail "unreachable: $response"
        return
    fi

    status="$(printf '%s\n' "$response" | grep '^EDUGAMES_METRICS ' | awk '{ print $2 }')"
    header="$(printf '%s\n' "$response" | tr -d '\r' | grep -i '^cache-control:' || true)"

    if [ "$status" = "$expected" ]; then
        pass "HTTP $expected"
    else
        fail "expected HTTP $expected, got ${status:-<none>}"
    fi

    case "$(printf '%s' "$header" | tr 'A-Z' 'a-z')" in
        "") pass "no Cache-Control on the $expected — nothing pins it" ;;
        *no-store*|*no-cache*|*"max-age=0"*) pass "$header" ;;
        *) fail "$header — an error response must not carry a TTL; drop \`always\` from the Cache-Control line in cache.conf" ;;
    esac
}

# The authorized cover route. `/library/covers/{uuid}/{width}.webp` is the one
# authorized image route that carries a file extension, so cache.conf's static
# catch-all claims it unless the `^~ /library/covers/` block above it is live.
# When the catch-all wins, every cover answers 404 off disk under that block's
# day-long `max-age` — measured on lara.edugames.uz on 2026-12-11, where the
# whole library shelf rendered placeholders and the edge held the 404s.
#
# The probe is a UUID no asset carries, so the pass is the *front controller's*
# 404: a branded body above the PHP floor, and no TTL of its own. Both halves
# matter — a tiny body means nginx answered, and a `max-age=86400` means the
# catch-all attached its policy to it.
check_cover_route() {
    path="/library/covers/00000000-0000-4000-8000-000000000000/192.webp"
    url="${HOST}${path}"
    CHECKS=$((CHECKS + 1))

    echo "$url"

    if ! response="$(curl -sS -o /dev/null -D - -w '\nEDUGAMES_METRICS %{http_code} %{size_download}\n' --max-time 20 "$url" 2>&1)"; then
        fail "unreachable: $response"
        return
    fi

    metrics="$(printf '%s\n' "$response" | grep '^EDUGAMES_METRICS ')"
    status="$(printf '%s\n' "$metrics" | awk '{ print $2 }')"
    size="$(printf '%s\n' "$metrics" | awk '{ print $3 }')"
    header="$(printf '%s\n' "$response" | tr -d '\r' | grep -i '^cache-control:' || true)"

    if [ "$status" = "404" ]; then
        pass "HTTP 404 for an unknown cover"
    else
        fail "expected HTTP 404, got ${status:-<none>} — the probe UUID should match no asset"
    fi

    if [ "${size:-0}" -gt "$PHP_404_BODY_FLOOR" ]; then
        pass "404 body ${size} B — the front controller answered, so the route is reachable"
    else
        fail "404 body ${size} B — nginx answered this off disk; the \`^~ /library/covers/\` block in cache.conf is not live, so every cover 404s"
    fi

    case "$(printf '%s' "$header" | tr 'A-Z' 'a-z')" in
        *max-age=86400*|*s-maxage=604800*) fail "$header — the static catch-all attached its TTL to a cover response" ;;
        *) pass "no static TTL on the cover route${header:+ ($header)}" ;;
    esac
}

# $1 method, $2 path, $3 expected status, $4 expected Content-Type prefix or "-",
# $5 "reload" | "empty" | "-" for the body the legacy-paths.conf answer carries.
check_legacy() {
    method="$1"
    path="$2"
    expected="$3"
    type="$4"
    body_mode="$5"
    url="${HOST}${path}"
    CHECKS=$((CHECKS + 1))

    echo "$method $url"

    body_file="$(mktemp)"
    if ! response="$(curl -sS -X "$method" -o "$body_file" -D - -w '\nEDUGAMES_METRICS %{http_code} %{size_download}\n' --max-time 20 "$url" 2>&1)"; then
        rm -f "$body_file"
        fail "unreachable: $response"
        return
    fi

    metrics="$(printf '%s\n' "$response" | grep '^EDUGAMES_METRICS ')"
    status="$(printf '%s\n' "$metrics" | awk '{ print $2 }')"
    size="$(printf '%s\n' "$metrics" | awk '{ print $3 }')"
    lowered="$(printf '%s' "$response" | tr 'A-Z' 'a-z')"

    if [ "$status" = "$expected" ]; then
        pass "HTTP $expected"
    else
        fail "expected HTTP $expected, got ${status:-<none>} — legacy-paths.conf is not live"
    fi

    case "$lowered" in
        *set-cookie:*) fail "Set-Cookie present — this reached PHP" ;;
        *) pass "no Set-Cookie" ;;
    esac

    if [ "$type" != "-" ]; then
        case "$lowered" in
            *"content-type: $type"*) pass "content-type: $type" ;;
            *) fail "content-type expected '$type'" ;;
        esac

        case "$lowered" in
            *"cache-control: no-store"*) pass "cache-control: no-store" ;;
            *) fail "cache-control: no-store absent — the edge may keep this answer" ;;
        esac
    fi

    case "$body_mode" in
        reload)
            if grep -q 'location.reload()' "$body_file"; then
                pass "body is the legacy reload script"
            else
                fail "body is not public/legacy-reload.js"
            fi
            ;;
        empty)
            if [ "${size:-1}" = "0" ]; then
                pass "empty body"
            else
                fail "expected an empty body, got ${size} B"
            fi
            ;;
    esac

    rm -f "$body_file"
}

# The /build/ filename is content-hashed and changes every release, so read one
# out of the manifest that shipped with this checkout rather than hardcoding it.
manifest="$ROOT/public/build/manifest.json"

if [ -f "$manifest" ]; then
    # The asset must be one the origin compresses (>= gzip_min_length), or the check measures the edge's compression instead of nginx's.
    hashed=""
    while IFS= read -r candidate; do
        if [ "$(wc -c <"$ROOT/public/build/$candidate" 2>/dev/null || echo 0)" -ge 1024 ]; then
            hashed="$candidate"
            break
        fi
    done < <(tr ',' '\n' <"$manifest" | grep -o '"file": *"[^"]*\.js"' | sed 's/.*"\(assets\/[^"]*\)"/\1/')

    if [ -n "$hashed" ]; then
        check "/build/$hashed" "public, max-age=31536000, immutable"
    else
        echo "SKIP  /build/ — no hashed .js entry of at least 1024 bytes (gzip_min_length) in public/build/manifest.json, so the origin compresses none of them" >&2
    fi
else
    echo "SKIP  /build/ — public/build/manifest.json missing; run npm run build" >&2
fi

# The hashed media copy, read out of the manifest that shipped with this checkout
# rather than hardcoded: its name changes with its content by design.
media_manifest="$ROOT/public/assets/media-manifest.json"

if [ -f "$media_manifest" ]; then
    for extension in mp4 webp; do
        hashed_media="$(tr ',' '\n' <"$media_manifest" | grep -o '"[^"]*\.[0-9a-f]\{8\}\.'"$extension"'"' | head -n 1 | tr -d '"')"

        if [ -n "$hashed_media" ]; then
            check "/assets/$hashed_media" "public, max-age=31536000, immutable"
        else
            echo "SKIP  hashed media — no hashed .$extension entry in public/assets/media-manifest.json" >&2
        fi
    done
else
    echo "SKIP  hashed media — public/assets/media-manifest.json missing" >&2
fi

check "/assets/notification/new-notification.mp3" "public, max-age=86400, s-maxage=604800"
check "/images/logo/logo-w.png" "public, max-age=86400, s-maxage=604800"
# A red line here when the script is pointed at the public hostname and the
# origin is right means Cloudflare is rewriting the value: Caching ->
# Configuration -> Browser Cache TTL overrides the origin unless it is set to
# "Respect Existing Headers". Measured on 2026-12-09 on both zones: the origin
# sent `max-age=0` and the edge served `max-age=14400`, which delays a new
# service worker by up to four hours. Check the origin with
# `curl -sI --resolve <host>:443:127.0.0.1 -k https://<host>/sw.js` before
# blaming this file.
check "/sw.js" "public, max-age=0, must-revalidate"
check "/service-worker.js" "public, max-age=0, must-revalidate"
check "/manifest.webmanifest" "public, max-age=3600" "revalidator" "application/manifest+json"
check "/bimi/logo.svg" "public, max-age=86400, s-maxage=604800"

# gzip.conf: text compressed at the origin, already-compressed bytes untouched.
# The /build/ entry also proves the label — nginx 1.21.5+ types `.js` as
# `text/javascript` and older builds as `application/javascript`, and gzip_types
# has to carry whichever one this host sends.
if [ -n "${hashed:-}" ]; then
    check_gzip "/build/$hashed" "compressed"
else
    echo "SKIP  gzip /build/ — no hashed .js entry of at least 1024 bytes (gzip_min_length) in public/build/manifest.json, so the origin compresses none of them" >&2
fi

check_gzip "/" "compressed"
check_gzip "/assets/tug-of-war/main.mp4" "identity"

# cache.conf static catch-all (ARCH-07): a probe for a file this site does not
# publish must 404 from disk. These are three of the seven real probe paths that
# were costing ~8 500 PHP boots a day. `llms.txt` and `.well-known/assetlinks.json`
# stay absent by owner decision (O-47), `ads.txt` since advertising was removed
# (O-594); if one is ever published, its line moves to a path that is not.
check_status "/llms.txt" "404" "the static catch-all in cache.conf is not live"
check_status "/.well-known/assetlinks.json" "404" "the /.well-known/ block in cache.conf is not live"

# A 200 here is a stale `public/ads.txt` naming a publisher this site no longer has.
check_status "/ads.txt" "404" "public/ads.txt is still deployed, the edge still holds its old copy (up to 7 days; check the origin with --resolve), or the static catch-all in cache.conf is not live"

check_cover_route

# An asset that is not there must not be cacheable. `/build/` is the block with
# the year-long `immutable` TTL, so it is the one that hurt; the unhashed image
# prefix is checked too because its 7-day `s-maxage` outlives a release.
check_error_uncacheable "/build/assets/verify-cache-headers-absent.css" "404"
check_error_uncacheable "/images/logo/verify-cache-headers-absent.png" "404"

# deny.conf (SEC-05/SEC-07): the dotfile deny. `public/.user.ini` stays on disk
# for PHP-FPM; only its HTTP path is refused.
check_status "/.user.ini" "404" "deny.conf is not included, or is included after location /"

# canonical-path.conf (ARCH-08): one URL per page.
check_status "/uz/games/" "301" "canonical-path.conf is not live — the trailing-slash duplicate still answers 200"
check_status "/uz//games" "301" "canonical-path.conf is not live — the duplicate-slash URL still 404s"

# legacy-paths.conf: assets and the analytics beacon requested by old-site pages
# still open in a tab. The script reloads the tab into the 301; nothing reaches PHP.
check_legacy GET "/game/arqon/script.js" "200" "application/javascript" "reload"
check_legacy GET "/game/assets/js/script.js" "200" "application/javascript" "reload"
check_legacy GET "/game/assets/css/style.css" "200" "text/css" "empty"
check_legacy POST "/api/free_game_analytics.php" "204" "-" "-"

echo
if [ "$FAILURES" -gt 0 ]; then
    echo "$FAILURES check(s) failed across $CHECKS url(s)."
    exit 1
fi

echo "All checks passed across $CHECKS url(s)."
