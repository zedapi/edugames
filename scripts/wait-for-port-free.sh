#!/usr/bin/env sh
# Wait until a TCP port has no listener, before a step starts nginx on it.
#
#   scripts/wait-for-port-free.sh 443
#   scripts/wait-for-port-free.sh 443 --timeout=10
#
# nginx retries bind() five times over two seconds and then exits, so a
# listener that is still shutting down reds the step with "Address already in
# use" and a line that names no process. This polls for up to --timeout
# seconds (default 30) and, when the port is still held, prints what holds it,
# so the failure names a process instead of a port number.
#
# Exit 0 the port is free, 1 it is still held at the timeout, 2 the arguments
# are wrong or no tool on this host can be asked -- which is never a pass,
# because an unasked port is not a free one.
set -u

PORT=""
TIMEOUT=30

for arg in "$@"; do
    case "$arg" in
        --timeout=*) TIMEOUT="${arg#--timeout=}" ;;
        -h|--help) sed -n '2,14p' "$0"; exit 0 ;;
        -*) echo "wait-for-port-free: unknown option: $arg" >&2; exit 2 ;;
        *)
            [ -z "$PORT" ] || { echo "wait-for-port-free: one port only: $arg" >&2; exit 2; }
            PORT="$arg"
            ;;
    esac
done

case "$PORT" in
    ''|*[!0-9]*) echo "usage: scripts/wait-for-port-free.sh <port> [--timeout=<seconds>]" >&2; exit 2 ;;
esac
case "$TIMEOUT" in
    ''|*[!0-9]*) echo "wait-for-port-free: --timeout takes whole seconds: $TIMEOUT" >&2; exit 2 ;;
esac

# Returns 2 when the port could not be asked about at all. The tool's own
# failure is never filtered into an empty answer: a pipeline that swallows it
# reports a held port as free, which is the one way this script must not fail.
listeners() {
    if command -v ss >/dev/null 2>&1; then
        raw="$(ss -ltnp 2>/dev/null)" || return 2
        printf '%s\n' "$raw" | awk -v suffix=":$PORT" 'NR > 1 && index($4, suffix) == length($4) - length(suffix) + 1'
    elif command -v lsof >/dev/null 2>&1; then
        # lsof exits 1 when nothing matches, which is an answer, not a failure.
        raw="$(lsof -nP -iTCP:"$PORT" -sTCP:LISTEN 2>/dev/null)"
        [ "$?" -le 1 ] || return 2
        printf '%s\n' "$raw" | awk 'NR > 1'
    else
        return 2
    fi
}

elapsed=0
while :; do
    held="$(listeners)" || {
        echo "wait-for-port-free: could not ask what holds port $PORT -- no ss or lsof, or the one present failed; the port was not checked" >&2
        exit 2
    }

    if [ -z "$held" ]; then
        if [ "$elapsed" -eq 0 ]; then
            echo "port $PORT is free"
        else
            echo "port $PORT freed after ${elapsed}s"
        fi
        exit 0
    fi

    [ "$elapsed" -lt "$TIMEOUT" ] || break
    sleep 1
    elapsed=$((elapsed + 1))
done

echo "wait-for-port-free: port $PORT is still held after ${TIMEOUT}s by:" >&2
printf '%s\n' "$held" >&2
exit 1
