#!/usr/bin/env bash
set -u

usage() {
    cat <<'USAGE'
usage: scripts/verify-uzkod-library-closed.sh [--host=uzkod.ru] [--scheme=https] [--port=443]
                                              [--origin=<addr>] [--probe-path=<path>]
                                              [--installed=<file>] [--web-root=<dir>] [--no-live]

Checks that the library corpus cannot be downloaded from the uzkod.ru vhost
(SR-01, owner row O-319), which charges nothing and sits in front of no edge.

  snippet     deploy/nginx/uzkod-library-deny.conf closes /edu-book/ and every
              .pdf path with a 404
  installed   the host file (--installed) is byte-identical to the snippet
  web root    --web-root carries no edu-book tree and no PDF
  live        a control path answers 200, while /edu-book/, the corpus prefix
              and --probe-path answer 403 or 404 — also for a Range request —
              and never application/pdf

Exit 0 = every executed check holds. Exit 1 = at least one does not.
Exit 2 = usage error, or the origin did not answer at all.
USAGE
}

ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
SNIPPET="$ROOT/deploy/nginx/uzkod-library-deny.conf"

HOST="uzkod.ru"
SCHEME="https"
PORT=443
ORIGIN=""
PROBE="/edu-book/edugames_books/verify-probe.pdf"
INSTALLED="/www/server/panel/vhost/nginx/extension/uzkod.ru/10-library-deny.conf"
WEB_ROOT="/www/wwwroot/uzkod.ru"
LIVE=1
for arg in "$@"; do
    case "$arg" in
        --host=*) HOST="${arg#--host=}" ;;
        --scheme=*) SCHEME="${arg#--scheme=}" ;;
        --port=*) PORT="${arg#--port=}" ;;
        --origin=*) ORIGIN="${arg#--origin=}" ;;
        --probe-path=*) PROBE="${arg#--probe-path=}" ;;
        --installed=*) INSTALLED="${arg#--installed=}" ;;
        --web-root=*) WEB_ROOT="${arg#--web-root=}" ;;
        --no-live) LIVE=0 ;;
        -h|--help) usage; exit 0 ;;
        *) usage >&2; exit 2 ;;
    esac
done

case "$SCHEME" in http|https) ;; *) usage >&2; exit 2 ;; esac
[ -f "$SNIPPET" ] || { echo "missing $SNIPPET — run this from a checkout" >&2; exit 2; }

FAILURES=0
fail() { echo "  FAIL  $1"; FAILURES=$((FAILURES + 1)); }
pass() { echo "  ok    $1"; }
skip() { echo "  skip  $1"; }

echo "1. committed snippet"

if grep -qxF 'location ^~ /edu-book/ {' "$SNIPPET"; then
    pass "closes the /edu-book/ prefix"
else
    fail "no \`location ^~ /edu-book/\` block"
fi

if grep -qxF 'location ~* \.pdf$ {' "$SNIPPET"; then
    pass "closes every .pdf path"
else
    fail "no \`location ~* \\.pdf$\` block"
fi

if [ "$(grep -cxF '    return 404;' "$SNIPPET")" -eq 2 ]; then
    pass "both blocks return 404"
else
    fail "expected two \`return 404;\` lines, found $(grep -cxF '    return 404;' "$SNIPPET")"
fi

echo
echo "2. installed snippet"

if [ ! -f "$INSTALLED" ]; then
    fail "$INSTALLED does not exist; the rule is committed but not installed"
elif cmp -s "$SNIPPET" "$INSTALLED"; then
    pass "$INSTALLED is byte-identical to the snippet"
else
    fail "$INSTALLED differs from the snippet (drift)"
fi

echo
echo "3. web root"

if [ ! -d "$WEB_ROOT" ]; then
    skip "$WEB_ROOT is not on this host"
else
    if [ -e "$WEB_ROOT/edu-book" ]; then
        fail "$WEB_ROOT/edu-book exists; the corpus is back under the web root"
    else
        pass "no edu-book tree under $WEB_ROOT"
    fi

    found="$(find "$WEB_ROOT" -iname '*.pdf' -print -quit 2>/dev/null)"
    if [ -n "$found" ]; then
        fail "a PDF sits under the web root: $found"
    else
        pass "no PDF under $WEB_ROOT"
    fi
fi

echo
echo "4. live: $SCHEME://$HOST:$PORT${ORIGIN:+ via $ORIGIN}"

if [ "$LIVE" -eq 0 ]; then
    skip "--no-live given; nothing was sent"
else
    command -v curl >/dev/null 2>&1 || { echo "curl not on PATH" >&2; exit 2; }

    bracket() { case "$1" in *:*) printf '[%s]' "$1" ;; *) printf '%s' "$1" ;; esac; }

    request() {
        local fmt="$1" path="$2"
        shift 2
        local res=()
        [ -n "$ORIGIN" ] && res=(--resolve "$HOST:$PORT:$(bracket "$ORIGIN")")
        curl -sk --max-time 15 "${res[@]}" -o /dev/null -w "$fmt" "$@" \
            "$SCHEME://$HOST:$PORT$path" 2>/dev/null
    }

    control="$(request '%{http_code}' /)"
    if [ "${control:-000}" = "000" ]; then
        echo "the origin never answered; nothing was checked" >&2
        exit 2
    fi
    if [ "$control" = "200" ]; then
        pass "control / answered 200, so a closed path below is the rule, not a dead host"
    else
        echo "control / answered $control; a 403/404 below would prove nothing" >&2
        exit 2
    fi

    closed() {
        local label="$1" path="$2"
        shift 2
        local meta code type
        meta="$(request '%{http_code} %{content_type}' "$path" "$@")"
        code="${meta%% *}"
        type="${meta#* }"
        case "$code" in
            403|404) ;;
            *) fail "$label answered $code; expected 403 or 404"; return ;;
        esac
        case "$type" in
            application/pdf*) fail "$label answered $code but served application/pdf"; return ;;
        esac
        pass "$label answered $code, $type"
    }

    closed "/edu-book/" /edu-book/
    closed "the corpus prefix" /edu-book/edugames_books/
    closed "$PROBE" "$PROBE"
    closed "$PROBE (Range 0-99)" "$PROBE" -r 0-99
fi

echo
if [ "$FAILURES" -gt 0 ]; then
    echo "$FAILURES check(s) failed."
    exit 1
fi

echo "All executed checks passed; every 'skip' above was NOT verified."
