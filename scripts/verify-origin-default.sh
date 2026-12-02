#!/usr/bin/env bash
set -u

usage() {
    cat <<'USAGE'
usage: scripts/verify-origin-default.sh <origin-ip> [--port=443] [--control-host=edugames.uz] [--admin-host=admin.edugames.uz]

Talks to the origin directly, bypassing Cloudflare, after
deploy/nginx/default-server.conf is installed (docs/ai/edge-policy.md).

  control      <control-host> with its own SNI completes a handshake, so an
               unreachable origin is never read as a pass
  no SNI       https://<origin-ip>/ has its TLS handshake refused
  unknown SNI  nosuch.example as SNI has its TLS handshake refused
  admin SNI    <admin-host> as SNI straight to the origin: reported as INFO,
               never pass or fail; a 2xx or 3xx answer means the SNI bypass
               is open until O-151 is answered

Exit 0 = every check holds. Exit 1 = at least one does not.
Exit 2 = the control request failed, so nothing was checked.
USAGE
}

IP=""
PORT=443
CONTROL="edugames.uz"
ADMIN="admin.edugames.uz"
for arg in "$@"; do
    case "$arg" in
        --port=*) PORT="${arg#--port=}" ;;
        --control-host=*) CONTROL="${arg#--control-host=}" ;;
        --admin-host=*) ADMIN="${arg#--admin-host=}" ;;
        -h|--help) usage; exit 0 ;;
        -*) usage >&2; exit 2 ;;
        *) IP="$arg" ;;
    esac
done
[ -n "$IP" ] || { usage >&2; exit 2; }

case "$IP" in
    *:*) ADDR="[$IP]" ;;
    *) ADDR="$IP" ;;
esac

FAILURES=0
fail() { echo "  FAIL  $1"; FAILURES=$((FAILURES + 1)); }
pass() { echo "  ok    $1"; }
info() { echo "  INFO  $1"; }

probe() {
    local code rc
    code="$(curl -sk -o /dev/null --max-time 10 -w '%{http_code}' "$@" 2>/dev/null)"
    rc=$?
    printf '%s %s' "${code:-000}" "$rc"
}

refused() {
    local name="$1"
    shift
    local result code rc
    result="$(probe "$@")"
    code="${result% *}"
    rc="${result#* }"
    case "$rc" in
        35|52) pass "$name: handshake refused (curl exit $rc)" ;;
        *) fail "$name: answered HTTP $code (curl exit $rc); expected a refused handshake" ;;
    esac
}

echo "origin default server ($ADDR:$PORT)"

CONTROL_RESULT="$(probe --resolve "$CONTROL:$PORT:$ADDR" "https://$CONTROL:$PORT/")"
if [ "${CONTROL_RESULT% *}" = "000" ]; then
    echo "control request to $CONTROL via $ADDR:$PORT failed (curl exit ${CONTROL_RESULT#* }); nothing checked" >&2
    exit 2
fi
pass "control: $CONTROL answered HTTP ${CONTROL_RESULT% *}"

refused "no SNI" "https://$ADDR:$PORT/"
refused "unknown SNI" --resolve "nosuch.example:$PORT:$ADDR" "https://nosuch.example:$PORT/"

ADMIN_RESULT="$(probe --resolve "$ADMIN:$PORT:$ADDR" "https://$ADMIN:$PORT/")"
case "$ADMIN_RESULT" in
    2??" "*|3??" "*) info "admin SNI: answered HTTP ${ADMIN_RESULT% *} - SNI bypass open until O-151 is answered" ;;
    "000 35"|"000 52") info "admin SNI: handshake refused (curl exit ${ADMIN_RESULT#* })" ;;
    *) info "admin SNI: answered HTTP ${ADMIN_RESULT% *} (curl exit ${ADMIN_RESULT#* })" ;;
esac

echo
if [ "$FAILURES" -gt 0 ]; then
    echo "$FAILURES origin default-server check(s) failed."
    exit 1
fi
echo "The origin refuses clients that name no site it serves."
