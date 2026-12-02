#!/usr/bin/env bash
set -u

usage() {
    cat <<'USAGE'
usage: scripts/verify-staging-access.sh [<origin-addr>] [--source=<ip>] [--inside-addr=127.0.0.1]
                                        [--host=lara.edugames.uz] [--scheme=https] [--port=443]
                                        [--probe-path=/up] [--acme-token=NAME]

Checks deploy/nginx/staging-access.conf (brief tasks/gsc-indexing-20261012, T5).

  snippet   satisfy any + deny all + auth_basic, the password file outside the
            repository and no htpasswd tracked, robots answered by the snippet
  outside   from an address the allow list does not hold: <probe-path> and /uz
            answer 401, also with forged X-Forwarded-For and CF-Connecting-IP;
            /robots.txt answers 200 text/plain with `Disallow: /`; with
            --acme-token the challenge file answers 200
  inside    the same <probe-path> through --inside-addr answers 200 without
            credentials (release.sh smoke URLs and QA scripts)

<origin-addr> is where the outside requests go, and the address curl leaves from
must not be in the allow list. On the staging host every own address is allowed,
so leave from a loopback alias the list does not hold:

  scripts/verify-staging-access.sh 127.0.0.1 --source=127.0.0.2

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

for directive in 'satisfy any;' 'deny all;' 'allow 127.0.0.1;' 'allow ::1;' \
    'rewrite ^/robots\.txt$ /__staging-robots.txt last;'; do
    if grep -qxF "$directive" "$SNIPPET"; then
        pass "carries \`$directive\`"
    else
        fail "lacks \`$directive\`"
    fi
done

if grep -qE '^auth_basic "[^"]+";$' "$SNIPPET"; then
    pass "server-level auth_basic is on"
else
    fail "no server-level auth_basic realm"
fi

USER_FILE="$(sed -n 's/^[[:space:]]*auth_basic_user_file[[:space:]]*\([^;]*\);.*/\1/p' "$SNIPPET")"
case "$USER_FILE" in
    /*) pass "password file is a host path ($USER_FILE)" ;;
    *) fail "auth_basic_user_file is missing or relative ('$USER_FILE')" ;;
esac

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

    case "$ADDR_IN" in
        127.*|::1|localhost)
            [ -n "$SOURCE" ] || { echo "loopback <origin-addr> needs --source=<ip outside the allow list>" >&2; exit 2; }
            ;;
    esac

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
    if [ "$code" = "401" ]; then
        pass "$PROBE answered 401"
    else
        fail "$PROBE answered $code; expected 401"
    fi

    code="$(code_of outside '%{http_code}' /uz)"
    if [ "$code" = "401" ]; then
        pass "/uz answered 401"
    else
        fail "/uz answered $code; expected 401"
    fi

    code="$(code_of outside '%{http_code}' "$PROBE" -H 'X-Forwarded-For: 127.0.0.1' -H 'X-Real-IP: 127.0.0.1' -H 'CF-Connecting-IP: 127.0.0.1')"
    if [ "$code" = "401" ]; then
        pass "forged X-Forwarded-For/CF-Connecting-IP: $PROBE answered 401"
    else
        fail "forged X-Forwarded-For/CF-Connecting-IP: $PROBE answered $code; expected 401"
    fi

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
            if printf '%s\n' "$body" | grep -qx 'Disallow: /'; then
                pass "/robots.txt answered 200 text/plain with 'Disallow: /'"
            else
                fail "/robots.txt has no 'Disallow: /' line"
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
        pass "$PROBE answered 200 without credentials"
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
