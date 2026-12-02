#!/usr/bin/env bash
set -u

cd "$(dirname "$0")/.." || exit 1
SCRIPT="$(pwd)/scripts/verify-release-config.sh"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/verify-release-config-test.XXXXXX")"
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
cat > "$STUBS/curl" <<'STUB'
#!/usr/bin/env bash
url="${*: -1}"
answer="$(grep -m1 -F "$url " "$HEALTH_ANSWERS" | cut -d' ' -f2-)"
[ -n "$answer" ] || { printf '\n000'; exit 7; }
printf '%s\n%s' "${answer#* }" "${answer%% *}"
STUB
chmod +x "$STUBS/curl"

conf() {
    cat <<CONF
APP_BASE="/srv/app"
UNITS="app-queue.service app-game.service app-quiz.service"
REALTIME_UNITS="$1"
REALTIME_DRAIN_SECONDS=120
REALTIME_DRAIN_INTERVAL=5
CONF
}

GOOD="app-game.service=http://127.0.0.1:1/healthz app-quiz.service=http://127.0.0.1:2/healthz"

run_case() {
    local name="$1" host="$2" repo="$3"
    shift 3
    local dir="$WORK/$name"
    mkdir -p "$dir"
    export HEALTH_ANSWERS="$dir/answers"
    : > "$HEALTH_ANSWERS"
    PATH="$STUBS:$PATH" bash "$SCRIPT" "$host" "$repo" "$@" > "$dir/out" 2>&1
    echo $? > "$dir/rc"
}

rc_is() { [ "$(cat "$WORK/$1/rc")" = "$2" ]; }
says() { grep -qF -- "$2" "$WORK/$1/out"; }

for name in edugames.uz lara.edugames.uz; do
    run_case "committed-$name" "deploy/release/$name.conf" "deploy/release/$name.conf" --offline
    check "committed $name.conf: offline checks hold" rc_is "committed-$name" 0
done

conf "$GOOD" > "$WORK/good.conf"
cp "$WORK/good.conf" "$WORK/good-copy.conf"
run_case matching "$WORK/good.conf" "$WORK/good-copy.conf" --offline
check "matching files: exit 0" rc_is matching 0
check "matching files: probes skipped" says matching "skip  health probes (--offline)"

{ conf "$GOOD"; echo "SMOKE_DELAY=9"; } > "$WORK/drift.conf"
run_case drift "$WORK/drift.conf" "$WORK/good.conf" --offline
check "drift: exit 1" rc_is drift 1
check "drift: named with the diff" says drift "+SMOKE_DELAY=9"

conf "app-game.service=http://127.0.0.1:1/healthz app-other.service=http://127.0.0.1:3/healthz" > "$WORK/stray.conf"
run_case stray-unit "$WORK/stray.conf" "$WORK/stray.conf" --offline
check "unit not in UNITS: exit 1" rc_is stray-unit 1
check "unit not in UNITS: named" says stray-unit "REALTIME_UNITS names app-other.service, which is not in UNITS"

conf "app-game.service= app-quiz.service=http://127.0.0.1:2/healthz" > "$WORK/empty-url.conf"
run_case empty-url "$WORK/empty-url.conf" "$WORK/empty-url.conf" --offline
check "empty health URL: exit 1" rc_is empty-url 1
check "empty health URL: named" says empty-url "app-game.service has no health URL"

conf "app-game.service app-quiz.service=http://127.0.0.1:2/healthz" > "$WORK/bare.conf"
run_case bare-unit "$WORK/bare.conf" "$WORK/bare.conf" --offline
check "unit without a health URL: exit 1" rc_is bare-unit 1

conf "" > "$WORK/none.conf"
run_case no-realtime "$WORK/none.conf" "$WORK/none.conf" --offline
check "empty REALTIME_UNITS: exit 1" rc_is no-realtime 1
check "empty REALTIME_UNITS: named" says no-realtime "REALTIME_UNITS is empty"

sed 's/^REALTIME_DRAIN_INTERVAL=.*/REALTIME_DRAIN_INTERVAL=0/' "$WORK/good.conf" > "$WORK/interval0.conf"
run_case interval-zero "$WORK/interval0.conf" "$WORK/interval0.conf" --offline
check "drain interval 0: exit 1" rc_is interval-zero 1
check "drain interval 0: named" says interval-zero "REALTIME_DRAIN_INTERVAL must be at least 1"

sed 's/^REALTIME_DRAIN_SECONDS=.*/REALTIME_DRAIN_SECONDS=2m/' "$WORK/good.conf" > "$WORK/seconds.conf"
run_case seconds-text "$WORK/seconds.conf" "$WORK/seconds.conf" --offline
check "non-numeric drain seconds: exit 1" rc_is seconds-text 1
check "non-numeric drain seconds: named" says seconds-text "REALTIME_DRAIN_SECONDS must be a whole number"

run_case missing "$WORK/nope.conf" "$WORK/good.conf" --offline
check "missing host file: exit 2" rc_is missing 2

answer() { printf '%s\n' "$@" > "$HEALTH_ANSWERS"; }
run_probe() {
    local name="$1"
    shift
    local dir="$WORK/$name"
    mkdir -p "$dir"
    export HEALTH_ANSWERS="$dir/answers"
    answer "$@"
    PATH="$STUBS:$PATH" bash "$SCRIPT" "$WORK/good.conf" "$WORK/good-copy.conf" > "$dir/out" 2>&1
    echo $? > "$dir/rc"
}

run_probe healthy \
    'http://127.0.0.1:1/healthz 200 {"ok":true,"rooms":0}' \
    'http://127.0.0.1:2/healthz 200 {"ok":true,"rooms":3}'
check "healthy probes: exit 0" rc_is healthy 0
check "healthy probes: rooms reported" says healthy "app-quiz.service health http://127.0.0.1:2/healthz rooms=3"

run_probe down \
    'http://127.0.0.1:1/healthz 200 {"rooms":0}'
check "unreachable health URL: exit 1" rc_is down 1
check "unreachable health URL: named" says down "app-quiz.service health http://127.0.0.1:2/healthz answered HTTP 000"

run_probe bad-status \
    'http://127.0.0.1:1/healthz 502 {"rooms":0}' \
    'http://127.0.0.1:2/healthz 200 {"rooms":0}'
check "non-200 health answer: exit 1" rc_is bad-status 1

run_probe no-rooms \
    'http://127.0.0.1:1/healthz 200 {"ok":true}' \
    'http://127.0.0.1:2/healthz 200 {"rooms":"0"}'
check "missing or non-numeric rooms: exit 1" rc_is no-rooms 1
check "missing rooms: named" says no-rooms "app-game.service health http://127.0.0.1:1/healthz has no whole-number rooms field"
check "string rooms: named" says no-rooms "app-quiz.service health http://127.0.0.1:2/healthz has no whole-number rooms field"

run_probe bool-rooms \
    'http://127.0.0.1:1/healthz 200 {"rooms":true}' \
    'http://127.0.0.1:2/healthz 200 {"rooms":0}'
check "boolean rooms: exit 1" rc_is bool-rooms 1

exit "$fail"
