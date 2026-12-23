#!/usr/bin/env bash
# Cases for scripts/wait-for-port-free.sh. Every case answers the script through
# an `ss` or `lsof` stub on PATH, so nothing here binds a port or reads the
# host's real sockets.
set -u

cd "$(dirname "$0")/.." || exit 1
SCRIPT="$(pwd)/scripts/wait-for-port-free.sh"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/wait-for-port-free-test.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT

fail=0
ok() { printf 'ok   %s\n' "$1"; }
bad() { printf 'FAIL %s\n' "$1"; fail=1; }
check() {
    local name="$1"
    shift
    if "$@"; then ok "$name"; else bad "$name"; fi
}

STUBS="$WORK/stubs"
mkdir -p "$STUBS"

# LINES holds the stub's "Local Address:Port" column, one listener per line; an
# empty file is a free port. CALLS counts invocations, so a case can free the
# port after a given number of polls.
cat > "$STUBS/ss" <<'STUB'
#!/usr/bin/env bash
calls=$(( $(cat "$STATE/calls" 2>/dev/null || echo 0) + 1 ))
echo "$calls" > "$STATE/calls"
echo 'State  Recv-Q Send-Q Local Address:Port Peer Address:Port Process'
if [ -f "$STATE/free-after" ] && [ "$calls" -gt "$(cat "$STATE/free-after")" ]; then
    exit 0
fi
while IFS= read -r addr; do
    [ -n "$addr" ] || continue
    printf 'LISTEN 0      511    %s              0.0.0.0:*         users:(("nginx",pid=1,fd=6))\n' "$addr"
done < "$STATE/lines"
STUB
cat > "$STUBS/lsof" <<'STUB'
#!/usr/bin/env bash
echo 'COMMAND PID USER FD TYPE DEVICE SIZE/OFF NODE NAME'
while IFS= read -r addr; do
    [ -n "$addr" ] || continue
    printf 'nginx 1 root 6u IPv4 1 0t0 TCP %s (LISTEN)\n' "$addr"
done < "$STATE/lines"
STUB
chmod +x "$STUBS/ss" "$STUBS/lsof"

STATE="$WORK/state"
mkdir -p "$STATE"
export STATE

run() {
    rm -f "$STATE/calls"
    PATH="$STUBS:$PATH" sh "$SCRIPT" "$@" > "$STATE/out" 2> "$STATE/err"
}

# A PATH holding only the tools the script needs, so no case can reach the
# host's own ss or lsof: with the real ss on PATH a case asserting "held"
# passes on a machine that happens to serve :443 and fails on one that does
# not, which is how this file first went green here and red on the runner.
sandbox() {
    local dir="$1" tool src
    mkdir -p "$dir"
    for tool in sh bash awk sed sleep cat; do
        src="$(command -v "$tool")"
        [ -n "$src" ] && ln -sf "$src" "$dir/$tool"
    done
}

said() { grep -qF -- "$1" "$STATE/out" "$STATE/err"; }

# A port nothing listens on.
: > "$STATE/lines"
rm -f "$STATE/free-after"
run 443
check "a free port exits 0" test $? -eq 0
check "a free port says so" said "port 443 is free"

# A port that stays held.
printf '0.0.0.0:443\n' > "$STATE/lines"
run 443 --timeout=2
check "a held port exits 1" test $? -eq 1
check "a held port names the timeout" said "still held after 2s"
check "a held port names what holds it" said "nginx"

# A port released while the script waits.
echo 2 > "$STATE/free-after"
run 443 --timeout=5
check "a port freed mid-wait exits 0" test $? -eq 0
check "a port freed mid-wait reports the delay" said "freed after"
rm -f "$STATE/free-after"

# The suffix match is exact: :4430 is not :443. Without the anchor every
# high port ending in the digits reads as the port under test.
printf '0.0.0.0:4430\n' > "$STATE/lines"
run 443 --timeout=1
check "a longer port is not the port asked for" test $? -eq 0

# IPv6 and a bound address both end in the port.
printf '[::]:443\n' > "$STATE/lines"
run 443 --timeout=1
check "an IPv6 listener is seen" test $? -eq 1
printf '127.0.0.1:443\n' > "$STATE/lines"
run 443 --timeout=1
check "a loopback listener is seen" test $? -eq 1

# lsof answers when ss is absent.
printf '0.0.0.0:443\n' > "$STATE/lines"
SS_HIDDEN="$WORK/no-ss"
sandbox "$SS_HIDDEN"
cp "$STUBS/lsof" "$SS_HIDDEN/lsof"
chmod +x "$SS_HIDDEN/lsof"
PATH="$SS_HIDDEN" "$SS_HIDDEN/sh" "$SCRIPT" 443 --timeout=1 > "$STATE/out" 2> "$STATE/err"
check "lsof answers when ss is absent" test $? -eq 1
check "the lsof path names what holds it" said "nginx"

# A tool that fails is never a free port. Filtering its failure into an empty
# answer is how a held port reads as free, which is the one way this must not
# fail; it was found when the lsof case first ran where nothing served :443.
FAILING="$WORK/failing-ss"
sandbox "$FAILING"
printf '#!/usr/bin/env bash\nexit 2\n' > "$FAILING/ss"
chmod +x "$FAILING/ss"
PATH="$FAILING" "$FAILING/sh" "$SCRIPT" 443 --timeout=1 > "$STATE/out" 2> "$STATE/err"
check "a failing ss exits 2" test $? -eq 2
check "a failing ss says the port was not checked" said "was not checked"

FAILING_LSOF="$WORK/failing-lsof"
sandbox "$FAILING_LSOF"
printf '#!/usr/bin/env bash\nexit 9\n' > "$FAILING_LSOF/lsof"
chmod +x "$FAILING_LSOF/lsof"
PATH="$FAILING_LSOF" "$FAILING_LSOF/sh" "$SCRIPT" 443 --timeout=1 > "$STATE/out" 2> "$STATE/err"
check "a failing lsof exits 2" test $? -eq 2

# lsof exits 1 when nothing matches, which is a free port and not a failure.
EMPTY_LSOF="$WORK/empty-lsof"
sandbox "$EMPTY_LSOF"
printf '#!/usr/bin/env bash\nexit 1\n' > "$EMPTY_LSOF/lsof"
chmod +x "$EMPTY_LSOF/lsof"
PATH="$EMPTY_LSOF" "$EMPTY_LSOF/sh" "$SCRIPT" 443 --timeout=1 > "$STATE/out" 2> "$STATE/err"
check "lsof finding nothing is a free port" test $? -eq 0

# Neither tool: never a pass.
BARE="$WORK/bare"
sandbox "$BARE"
: > "$STATE/lines"
PATH="$BARE" "$BARE/sh" "$SCRIPT" 443 --timeout=1 > "$STATE/out" 2> "$STATE/err"
check "no tool to ask exits 2" test $? -eq 2
check "no tool to ask says the port was not checked" said "was not checked"

# Argument handling.
run
check "no port exits 2" test $? -eq 2
run 443 80
check "two ports exit 2" test $? -eq 2
run https
check "a non-numeric port exits 2" test $? -eq 2
run 443 --timeout=soon
check "a non-numeric timeout exits 2" test $? -eq 2
run 443 --unknown
check "an unknown option exits 2" test $? -eq 2

[ "$fail" = 0 ] && echo "all cases passed"
exit "$fail"
