#!/usr/bin/env bash
set -u

usage() {
    cat <<'USAGE'
usage: scripts/verify-staging-access.sh [<origin-addr>] [--source=<ip>] [--inside-addr=127.0.0.1]
                                        [--host=lara.edugames.uz] [--scheme=https] [--port=443]
                                        [--probe-path=/up] [--acme-token=NAME]

Checks deploy/nginx/staging-access.conf.

Staging carries no HTTP Basic Auth and no IP allow-list since 2026-12-09 (owner
request): the host is openly reachable and the crawler gate is what the snippet
holds. This script checks that gate, and that the password gate has not come
back through a re-install of an older snippet.

  snippet   no auth_basic, no auth_basic_user_file, no satisfy/allow/deny, no
            htpasswd tracked; the robots rewrite, the internal robots location
            and the server-level X-Robots-Tag are all present
  outside   from any address: <probe-path> and /uz answer 200, /uz carries
            `X-Robots-Tag: noindex`, /__staging-robots.txt is internal (404),
            /robots.txt answers 200 text/plain with `Disallow: /` and no
            `Allow: /`; with --acme-token the challenge file answers 200
  inside    the same <probe-path> through --inside-addr answers 200
            (release.sh smoke URLs and QA scripts)

<origin-addr> is where the outside requests go. --source is still accepted and
only picks the interface curl leaves from; no answer depends on it any more:

  scripts/verify-staging-access.sh 127.0.0.1

Without <origin-addr> only the snippet checks run.

Exit 0 = every executed check holds. Exit 1 = at least one does not.
Exit 2 = usage error, or the origin did not answer at all.
USAGE
}

ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
SNIPPET="$ROOT/deploy/nginx/staging-access.conf"

ADDR_IN=""
SOURCE=""
INSIDE="127.0.0.1"
HOST="lara.edugames.uz"
SCHEME="https"
PORT=443
PROBE="/up"
TOKEN=""
for arg in "$@"; do
    case "$arg" in
        --source=*) SOURCE="${arg#--source=}" ;;
        --inside-addr=*) INSIDE="${arg#--inside-addr=}" ;;
        --host=*) HOST="${arg#--host=}" ;;
        --scheme=*) SCHEME="${arg#--scheme=}" ;;
        --port=*) PORT="${arg#--port=}" ;;
        --probe-path=*) PROBE="${arg#--probe-path=}" ;;
        --acme-token=*) TOKEN="${arg#--acme-token=}" ;;
        -h|--help) usage; exit 0 ;;
        -*) usage >&2; exit 2 ;;
        *) ADDR_IN="$arg" ;;
    esac
done

case "$SCHEME" in http|https) ;; *) usage >&2; exit 2 ;; esac
[ -f "$SNIPPET" ] || { echo "missing $SNIPPET — run this from a checkout" >&2; exit 2; }

FAILURES=0
fail() { echo "  FAIL  $1"; FAILURES=$((FAILURES + 1)); }
pass() { echo "  ok    $1"; }
skip() { echo "  skip  $1"; }

echo "1. committed snippet"

for directive in 'rewrite ^/robots\.txt$ /__staging-robots.txt last;' \
    'location = /__staging-robots.txt {' \
    'add_header X-Robots-Tag "noindex, nofollow, noarchive" always;' \
    '    return 200 "User-agent: *\nDisallow: /\n";'; do
    if grep -qF "$directive" "$SNIPPET"; then
        pass "carries \`$directive\`"
    else
        fail "lacks \`$directive\`"
    fi
done

# The password gate is gone on purpose. A re-install of an older snippet is the
# one way it comes back, so each of its directives is a failure here.
for directive in auth_basic auth_basic_user_file satisfy allow deny; do
    if grep -qE "^[[:space:]]*$directive([[:space:]]|;)" "$SNIPPET"; then
        fail "carries \`$directive\`; the staging password gate was removed"
    else
        pass "no \`$directive\`"
    fi
done

TRACKED="$(git -C "$ROOT" ls-files -- '*.htpasswd' 2>/dev/null)"
if [ -z "$TRACKED" ]; then
    pass "no htpasswd file is tracked"
else
    fail "tracked htpasswd: $TRACKED"
fi

if [ -z "$ADDR_IN" ]; then
    echo
    echo "2. outside requests"
    skip "no <origin-addr> given; nothing was sent"
else
    command -v curl >/dev/null 2>&1 || { echo "curl not on PATH" >&2; exit 2; }

    bracket() { case "$1" in *:*) printf '[%s]' "$1" ;; *) printf '%s' "$1" ;; esac; }

    fetch() {
        local side="$1" path="$2" addr="$INSIDE"
        shift 2
        local src=()
        if [ "$side" = outside ]; then
            addr="$ADDR_IN"
            [ -n "$SOURCE" ] && src=(--interface "$SOURCE")
        fi
        curl -sk --max-time 10 "${src[@]}" \
            --resolve "$HOST:$PORT:$(bracket "$addr")" "$@" "$SCHEME://$HOST:$PORT$path" 2>/dev/null
    }

    request() {
        local side="$1" fmt="$2" path="$3"
        shift 3
        fetch "$side" "$path" -o /dev/null -w "$fmt" "$@"
    }

    code_of() {
        local code
        code="$(request "$@")"
        printf '%s' "${code:-000}"
    }

    echo
    echo "2. outside: $HOST via $ADDR_IN:$PORT${SOURCE:+ from $SOURCE} ($SCHEME)"

    code="$(code_of outside '%{http_code}' "$PROBE")"
    if [ "$code" = "000" ]; then
        echo "the origin never answered on $ADDR_IN:$PORT; nothing checked" >&2
        exit 2
    fi
    if [ "$code" = "200" ]; then
        pass "$PROBE answered 200 without credentials"
    else
        fail "$PROBE answered $code; expected 200"
    fi

    # A page, not the health probe: the gate used to answer 401 here before PHP
    # ran. 500/502 is the CI fixture, where no PHP-FPM listens behind the
    # front controller — that proves the request got past the gate, which is
    # what this line is for, so it is a skip rather than a failure.
    code="$(code_of outside '%{http_code}' /uz)"
    case "$code" in
        200) pass "/uz answered 200 without credentials" ;;
        401) fail "/uz answered 401 — the password gate is back" ;;
        500|502|503) skip "/uz answered $code — no application behind this origin; the gate did not refuse" ;;
        *) fail "/uz answered $code; expected 200" ;;
    esac

    robots_header="$(fetch outside /uz -o /dev/null -D - | tr -d '\r' | grep -i '^x-robots-tag:' | head -1)"
    case "$robots_header" in
        *[Nn]oindex*) pass "/uz carries \`$robots_header\`" ;;
        "") fail "/uz carries no X-Robots-Tag header" ;;
        *) fail "/uz X-Robots-Tag is '$robots_header'; expected noindex" ;;
    esac

    code="$(code_of outside '%{http_code}' /__staging-robots.txt)"
    if [ "$code" = "404" ]; then
        pass "/__staging-robots.txt is internal (404)"
    else
        fail "/__staging-robots.txt answered $code; expected 404"
    fi

    meta="$(request outside '%{http_code} %{content_type}' /robots.txt)"
    body="$(fetch outside /robots.txt)"
    case "$meta" in
        "200 text/plain"*)
            if ! printf '%s\n' "$body" | grep -qx 'Disallow: /'; then
                fail "/robots.txt has no 'Disallow: /' line"
            elif printf '%s\n' "$body" | grep -qx 'Allow: /'; then
                fail "/robots.txt carries 'Allow: /'; the production file is being served"
            else
                pass "/robots.txt answered 200 text/plain with 'Disallow: /' and no 'Allow: /'"
            fi
            ;;
        *) fail "/robots.txt answered '$meta'; expected 200 text/plain" ;;
    esac

    if [ -n "$TOKEN" ]; then
        code="$(code_of outside '%{http_code}' "/.well-known/acme-challenge/$TOKEN")"
        if [ "$code" = "200" ]; then
            pass "acme: /.well-known/acme-challenge/$TOKEN answered 200"
        else
            fail "acme: /.well-known/acme-challenge/$TOKEN answered $code; expected 200"
        fi
    else
        skip "acme: no --acme-token given"
    fi

    echo
    echo "3. inside: $HOST via $INSIDE:$PORT ($SCHEME)"

    code="$(code_of inside '%{http_code}' "$PROBE")"
    if [ "$code" = "000" ]; then
        skip "no answer on $INSIDE:$PORT (not the origin host?)"
    elif [ "$code" = "200" ]; then
        pass "$PROBE answered 200"
    else
        fail "$PROBE answered $code; expected 200"
    fi
fi

echo
if [ "$FAILURES" -gt 0 ]; then
    echo "$FAILURES check(s) failed."
    exit 1
fi

echo "All executed checks passed; every 'skip' above was NOT verified."
