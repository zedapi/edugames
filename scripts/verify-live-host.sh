#!/usr/bin/env bash
set -uo pipefail

usage() {
    cat <<'USAGE'
usage: scripts/verify-live-host.sh --site=edugames.uz|lara.edugames.uz

Checks what scripts/install-live-host.sh put on this host, and the running
supervisor when there is one. It changes nothing and prints no secret. Run it as
root on the origin host.

Exit 0 = every executed check holds. Exit 1 = at least one does not.
Exit 2 = the check could not run, or the feature is not installed; not a pass.
USAGE
}

SITE=""
for arg in "$@"; do
    case "$arg" in
        --site=*) SITE="${arg#--site=}" ;;
        -h|--help) usage; exit 0 ;;
        *) usage >&2; exit 2 ;;
    esac
done

REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
. "$REPO_DIR/scripts/live-host-common.sh" || exit 2
live_site "$SITE" || { usage >&2; exit 2; }
[ "$(id -u)" = 0 ] || { echo "run this as root on the origin host" >&2; exit 2; }
for tool in systemctl ss curl getent runuser; do
    command -v "$tool" >/dev/null 2>&1 || { echo "$tool not on PATH" >&2; exit 2; }
done

FAILURES=0
SKIPPED=0
fail() { echo "  FAIL  $1"; FAILURES=$((FAILURES + 1)); }
pass() { echo "  ok    $1"; }
skip() { echo "  skip  $1"; SKIPPED=$((SKIPPED + 1)); }
expect() {
    local good="$1" bad="$2"
    shift 2
    if "$@"; then pass "$good"; else fail "$bad"; fi
}
property() { systemctl show -p "$1" --value "$LIVE_UNIT" 2>/dev/null; }

echo "YouTube Live supervisor ($SITE)"
if [ ! -e "$LIVE_UNIT_FILE" ] && [ ! -e "$LIVE_ENV_FILE" ] && ! getent passwd "$LIVE_USER" >/dev/null; then
    echo "  not installed on this host"
    exit 2
fi

echo
echo "unit"
if [ ! -f "$LIVE_UNIT_FILE" ]; then
    fail "$LIVE_UNIT_FILE is missing"
elif live_render_unit "$REPO_DIR/$LIVE_COMMITTED_UNIT" | cmp -s - "$LIVE_UNIT_FILE"; then
    pass "$LIVE_UNIT_FILE equals the committed unit"
else
    fail "$LIVE_UNIT_FILE differs from the committed unit"
fi
DROPINS="$(property DropInPaths)"
expect "no drop-in changes the unit" "drop-ins change the unit: $DROPINS" [ -z "$DROPINS" ]
expect "systemd has the current definition loaded" "systemctl daemon-reload is owed" [ "$(property NeedDaemonReload)" != yes ]
RELEASE_CONFIG="$LIVE_ROOT/etc/edugames-release/$SITE.conf"
if [ ! -f "$RELEASE_CONFIG" ]; then
    skip "no $RELEASE_CONFIG on this host"
elif grep -qF "$LIVE_UNIT" "$RELEASE_CONFIG"; then
    fail "$RELEASE_CONFIG names $LIVE_UNIT, so a release would restart it"
else
    pass "a release does not touch $LIVE_UNIT"
fi

echo
echo "user and files"
PROBLEM="$(live_user_problem)"
expect "user $LIVE_USER has no shell and no other group" "user $LIVE_USER $PROBLEM" [ -z "$PROBLEM" ]
if [ ! -f "$LIVE_ENV_FILE" ]; then
    fail "$LIVE_ENV_FILE is missing"
else
    MODE="$(stat -c '%a %U %G' "$LIVE_ENV_FILE")"
    expect "$LIVE_ENV_FILE is 0640 root:$LIVE_USER" "$LIVE_ENV_FILE is $MODE; expected 640 root $LIVE_USER" [ "$MODE" = "640 root $LIVE_USER" ]
    FOREIGN="$(live_foreign_lines "$LIVE_ENV_FILE")"
    expect "it holds only the keys of this service" "it holds foreign entries: ${FOREIGN//$'\n'/, }" [ -z "$FOREIGN" ]
    STALE="$(live_stale_lines "$LIVE_ENV_FILE")"
    expect "its ports, display, address and browser are the ones of $SITE" "these keys differ from the ones of $SITE: ${STALE//$'\n'/, }" [ -z "$STALE" ]
    expect "the shared secret is set" "the shared secret is missing, repeated or shorter than 32 characters" live_secret_ready "$LIVE_ENV_FILE"
    if [ ! -f "$LIVE_OTHER_ENV_FILE" ]; then
        skip "no $LIVE_OTHER_ENV_FILE to compare the secret with"
    elif ! OWN="$(live_secret_digest "$LIVE_ENV_FILE")" || ! OTHER="$(live_secret_digest "$LIVE_OTHER_ENV_FILE")"; then
        skip "a secret is empty, so the two sites were not compared"
    else
        expect "the other site has another secret" "production and staging share one secret; give each its own" [ "$OWN" != "$OTHER" ]
    fi
fi
for file in shared/.env current/bootstrap/cache/config.php; do
    if [ ! -e "$LIVE_ROOT$LIVE_APP_BASE/$file" ]; then
        skip "no $LIVE_APP_BASE/$file"
    elif ! getent passwd "$LIVE_USER" >/dev/null; then
        skip "$LIVE_APP_BASE/$file: no user to ask as"
    elif runuser -u "$LIVE_USER" -- test -r "$LIVE_ROOT$LIVE_APP_BASE/$file"; then
        fail "$LIVE_USER can read $LIVE_APP_BASE/$file"
    else
        pass "$LIVE_USER cannot read $LIVE_APP_BASE/$file"
    fi
done
for file in realtime/live-supervisor.cjs realtime/live/supervisor.cjs node_modules/dotenv/package.json; do
    expect "the active release carries $file" "the active release has no readable $file" \
        runuser -u "$LIVE_USER" -- test -r "$LIVE_ROOT$LIVE_APP_BASE/current/$file"
done

echo
echo "Chromium"
if [ ! -x "$LIVE_ROOT$LIVE_CHROMIUM_DIR/chrome" ]; then
    fail "$LIVE_CHROMIUM_DIR/chrome is missing"
else
    expect "revision $LIVE_CHROMIUM_REVISION ($LIVE_CHROMIUM_VERSION) has the recorded checksum" "$LIVE_CHROMIUM_DIR has another checksum" \
        [ "$(live_tree_sha256 "$LIVE_ROOT$LIVE_CHROMIUM_DIR")" = "$LIVE_CHROMIUM_TREE_SHA256" ]
    expect "only root can change it" "it holds a link, or an entry another user can change" \
        [ -z "$(live_unsafe_entries "$LIVE_ROOT$LIVE_CHROMIUM_DIR")" ]
    LIBRARIES="$(live_missing_libraries "$LIVE_ROOT$LIVE_CHROMIUM_DIR/chrome")"
    expect "its libraries are present" "it misses libraries: ${LIBRARIES//$'\n'/ }" [ -z "$LIBRARIES" ]
fi
expect "the service user may create the namespaces of the sandbox" "the service user cannot create user, process and network namespaces" \
    runuser -u "$LIVE_USER" -- unshare --user --pid --net --fork true

echo
echo "nginx"
NGINX_DIRS=()
for dir in ${NGINX_CONF_DIRS:-/www/server/panel/vhost/nginx /www/server/nginx/conf /etc/nginx}; do
    [ ! -d "$LIVE_ROOT$dir" ] || NGINX_DIRS+=("$LIVE_ROOT$dir")
done
if [ "${#NGINX_DIRS[@]}" -eq 0 ]; then
    skip "no nginx configuration found"
else
    EXPOSED="$(grep -rlE ":($LIVE_STAGE_PORT|$LIVE_CONTROL_PORT)([^0-9]|\$)" "${NGINX_DIRS[@]}" 2>/dev/null)"
    expect "no configuration names port $LIVE_STAGE_PORT or $LIVE_CONTROL_PORT" "these files name a port of the supervisor: ${EXPOSED//$'\n'/ }" [ -z "$EXPOSED" ]
fi

listeners() { ss -Hltnp 2>/dev/null | awk -v end=":$1" 'substr($4, length($4) - length(end) + 1) == end'; }

echo
echo "running service"
STATE="$(property ActiveState)"
if [ "$STATE" != active ]; then
    for port in "$LIVE_STAGE_PORT" "$LIVE_CONTROL_PORT"; do
        expect "port $port is free" "port $port is taken by another process" [ -z "$(listeners "$port")" ]
    done
fi
if [ "$STATE" = failed ]; then
    fail "$LIVE_UNIT is failed; read journalctl -u $LIVE_UNIT"
elif [ "$STATE" != active ]; then
    skip "$LIVE_UNIT is ${STATE:-unknown}; the checks of the running service did not run"
else
    PID="$(property MainPID)"
    PROC="$LIVE_ROOT/proc"
    expect "the service runs as $LIVE_USER" "the service does not run as $LIVE_USER" \
        [ "$(awk '/^Uid:/ { print $2 }' "$PROC/$PID/status" 2>/dev/null)" = "$(id -u "$LIVE_USER" 2>/dev/null)" ]
    for port in "$LIVE_STAGE_PORT" "$LIVE_CONTROL_PORT"; do
        BOUND="$(listeners "$port")"
        if [ "$(awk '{ print $4 }' <<< "$BOUND")" != "127.0.0.1:$port" ]; then
            fail "port $port is not bound to 127.0.0.1 alone"
        elif [[ "$BOUND" != *"pid=$PID,"* ]]; then
            fail "port $port belongs to another process"
        else
            pass "port $port is bound to 127.0.0.1 alone, by the service itself"
        fi
    done
    HEALTH="$(curl -fsS --max-time 5 "http://127.0.0.1:$LIVE_CONTROL_PORT/healthz" 2>/dev/null)"
    expect "/healthz answers" "/healthz does not answer" grep -q '"ok":true' <<< "$HEALTH"
    BEAT="$(property WatchdogTimestampMonotonic)"
    expect "the loaded unit has a 10 s watchdog" "the loaded unit has no 10 s watchdog" [ "$(property WatchdogUSec)" = 10s ]
    expect "the watchdog is being fed" "the watchdog was never fed" [ "${BEAT:-0}" -gt 0 ]
    if tr '\0' '\n' < "$PROC/$PID/environ" 2>/dev/null | grep -q '^LIVE_TEST_'; then
        fail "a LIVE_TEST_ variable is set"
    else
        pass "no LIVE_TEST_ variable is set"
    fi
    DISPLAY_NUMBER="${LIVE_DISPLAY#:}"
    if [ -S "$LIVE_ROOT/tmp/.X11-unix/X$DISPLAY_NUMBER" ] || ss -Hxl 2>/dev/null | grep -qE "@/tmp/\.X11-unix/X$DISPLAY_NUMBER( |\$)" ||
        [ -n "$(listeners $((6000 + DISPLAY_NUMBER)))" ]; then
        fail "display $LIVE_DISPLAY can be reached from outside the service"
    else
        pass "display $LIVE_DISPLAY cannot be reached from outside the service"
    fi
    CONTACT="$(journalctl -o cat --no-pager "_SYSTEMD_INVOCATION_ID=$(property InvocationID)" 2>/dev/null | grep '"event":"control_contact"' | tail -n 1)"
    if [ -z "$CONTACT" ]; then
        skip "the journal holds no answer of the application yet"
    else
        expect "the application answers and accepts the secret" "the application does not answer or refuses the secret; read journalctl -u $LIVE_UNIT" \
            grep -q '"result":"ok"' <<< "$CONTACT"
    fi
    RENDERERS=0
    OPEN=0
    for process in $(cat "$LIVE_ROOT/sys/fs/cgroup$(property ControlGroup)/cgroup.procs" 2>/dev/null); do
        COMMAND="$(tr '\0' ' ' < "$PROC/$process/cmdline" 2>/dev/null)"
        [[ "$COMMAND" != *--no-sandbox* ]] || OPEN=$((OPEN + 1))
        [[ "$COMMAND" == *--type=renderer* ]] || continue
        RENDERERS=$((RENDERERS + 1))
        awk '/^NSpid:/ { spaces = NF } /^Seccomp:/ { mode = $2 } END { exit !(spaces > 2 && mode == 2) }' "$PROC/$process/status" 2>/dev/null ||
            OPEN=$((OPEN + 1))
    done
    if [ "$RENDERERS" -eq 0 ]; then
        skip "no browser is running, so its sandbox was not looked at"
    else
        expect "$RENDERERS page process(es) run inside the sandbox" "$OPEN process(es) run outside the sandbox" [ "$OPEN" -eq 0 ]
    fi
fi

echo
if [ "$FAILURES" -gt 0 ]; then
    echo "$FAILURES check(s) failed; $SKIPPED skipped."
    exit 1
fi
echo "All executed checks passed; $SKIPPED skipped, which were NOT verified."
