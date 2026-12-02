#!/usr/bin/env bash
set -u

cd "$(dirname "$0")/../.." || exit 1
SCRIPT="$(pwd)/deploy/logrotate/verify-log-retention.sh"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/verify-log-retention-test.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT

fail=0
ok() { printf 'ok   %s\n' "$1"; }
bad() { printf 'FAIL %s\n' "$1"; fail=1; }
check() {
    local name="$1"
    shift
    if "$@"; then ok "$name"; else bad "$name"; fi
}

ME="$(id -un)"
MY_GROUP="$(id -gn)"

STUBS="$WORK/stubs"
mkdir -p "$STUBS"

# The interval and the generation count are read out of the entry it is given,
# the way logrotate itself reads them: a stub that hardcodes `after 1 days` is
# what kept the frequency surface green through every case (SR-02).
cat > "$STUBS/logrotate" <<'STUB'
#!/usr/bin/env bash
entry="${!#}"
if [ -n "${STUB_ERROR:-}" ]; then
    echo "error: $STUB_ERROR"
    exit "${STUB_RC:-1}"
fi
glob="$(awk '/\{/ { for (i = 1; i <= NF; i++) if ($i ~ /^\//) { print $i; exit } }' "$entry")"
rotations="${STUB_ROTATIONS:-$(awk '$1 == "rotate" { print $2; exit }' "$entry")}"
freq="$(awk '$1 == "hourly" || $1 == "daily" || $1 == "weekly" || $1 == "monthly" || $1 == "yearly" { print $1; exit }' "$entry")"
case "$freq" in
    hourly) interval="after 1 hours" ;;
    daily) interval="after 1 days" ;;
    "") interval="1048576 bytes" ;;
    *) interval="$freq" ;;
esac
echo "reading config file $entry"
echo "rotating pattern: $glob  ${STUB_INTERVAL:-$interval} ($rotations rotations)"
exit "${STUB_RC:-0}"
STUB
chmod +x "$STUBS/logrotate"

# The verify script reads the invocation cadence from this unit, so every case
# states it rather than inheriting whatever the machine running the suite has.
cat > "$STUBS/systemctl" <<'STUB'
#!/usr/bin/env bash
if [ -n "${STUB_CALENDAR+x}" ]; then
    printf '%s\n' "$STUB_CALENDAR"
else
    printf '%s\n' "{ OnCalendar=*-*-* 00:00:00 ; next_elapse=Fri 2026-11-13 00:00:00 +05 }"
fi
STUB
chmod +x "$STUBS/systemctl"

# Writes one logrotate entry. $1 target file, then rotate/maxsize/create/pid overrides.
write_entry() {
    local out="$1" glob="$2" rotate="$3" maxsize="$4" create="$5" su="$6" pid="$7"
    cat > "$out" <<ENTRY
# a comment that names $glob and must not be read as a path specification
$glob {
    daily
    rotate $rotate
    maxsize $maxsize
    compress
    delaycompress
    missingok
    notifempty
    create $create
    su $su
    sharedscripts
    postrotate
        [ -f $pid ] && kill -USR1 \$(cat $pid) || true
    endscript
}
ENTRY
}

# Builds a case directory: a reference, a logrotate.d with one entry, a log dir
# with one live log, and a pid file. Overrides are applied to the live entry.
build() {
    local name="$1" rotate="${2:-14}" maxsize="${3:-200M}" create="${4:-0600 $ME $MY_GROUP}" pid_override="${5:-}"
    local base="$WORK/$name"
    mkdir -p "$base/logrotate.d" "$base/wwwlogs"
    : > "$base/nginx.pid"
    : > "$base/wwwlogs/edugames.uz.log"
    write_entry "$base/reference" "$base/wwwlogs/*.log" 14 200M "0600 $ME $MY_GROUP" "$ME $MY_GROUP" "$base/nginx.pid"
    write_entry "$base/logrotate.d/aapanel-www" "$base/wwwlogs/*.log" "$rotate" "$maxsize" "$create" "$ME $MY_GROUP" "${pid_override:-$base/nginx.pid}"
    printf '%s' "$base"
}

run_case() {
    local name="$1"
    shift
    local base="$WORK/$name"
    PATH="$STUBS:$PATH" bash "$SCRIPT" \
        --entry="$base/logrotate.d/aapanel-www" \
        --dir="$base/logrotate.d" \
        --conf="$base/logrotate.conf" \
        --cron-daily="$base/cron-daily" \
        --reference="$base/reference" \
        "$@" > "$base/out" 2>&1
    echo $? > "$base/rc"
}

rc_is() { [ "$(cat "$WORK/$1/rc")" = "$2" ]; }
says() { grep -qF -- "$2" "$WORK/$1/out"; }
silent() { ! grep -qF -- "$2" "$WORK/$1/out"; }
no_fail() { ! grep -q '^  FAIL' "$WORK/$1/out"; }

build healthy >/dev/null
run_case healthy
check "a host at the committed window: exit 0" rc_is healthy 0
check "a host at the committed window: no FAIL line" no_fail healthy
check "a host at the committed window: the window is named" says healthy "retention is rotate 14"
check "a host at the committed window: the dry run is quoted" says healthy "logrotate -d: rotating pattern:"

# SR-01: `rotate 14` under `weekly` is 98 days. Two independent signals must
# catch it — this script's own parse, and logrotate's reading of the same file.
build weekly-frequency >/dev/null
sed -i "s/^    daily$/    weekly/" "$WORK/weekly-frequency/logrotate.d/aapanel-www"
run_case weekly-frequency
check "weekly with rotate 14: exit 1" rc_is weekly-frequency 1
check "weekly with rotate 14: the parsed frequency is named" says weekly-frequency "frequency is weekly; the committed policy is daily, so 14 generations are not 14 days"
check "weekly with rotate 14: logrotate's own reading disagrees too" says weekly-frequency "logrotate -d does not read the entry as 'after 1 days'"
check "weekly with rotate 14: the closing claim is never printed" silent weekly-frequency "14-day window"

build no-frequency >/dev/null
sed -i "/^    daily$/d" "$WORK/no-frequency/logrotate.d/aapanel-www"
run_case no-frequency
check "no frequency at all: exit 1" rc_is no-frequency 1
check "no frequency at all: maxsize as the only trigger is named" says no-frequency "no rotation frequency at all; maxsize is then the only trigger"
check "no frequency at all: logrotate reads it as a byte trigger" says no-frequency "logrotate -d does not read the entry as 'after 1 days'"

build interval-disagrees >/dev/null
STUB_INTERVAL="weekly" run_case interval-disagrees
check "a daily file that logrotate reads as weekly: exit 1" rc_is interval-disagrees 1
check "a daily file that logrotate reads as weekly: the dry run is the one that fails" says interval-disagrees "logrotate -d does not read the entry as 'after 1 days'"
check "a daily file that logrotate reads as weekly: the parsed frequency still passes" says interval-disagrees "ok    frequency is daily"

build hourly-invocation >/dev/null
STUB_CALENDAR="{ OnCalendar=hourly ; next_elapse=Thu 2026-11-12 15:00:00 +05 }" run_case hourly-invocation
check "logrotate invoked hourly: exit 1" rc_is hourly-invocation 1
check "logrotate invoked hourly: maxsize can then rotate early" says hourly-invocation "maxsize rotates before the interval, so 14 generations can be fewer than 14 days"

build cadence-unreadable >/dev/null
STUB_CALENDAR="" run_case cadence-unreadable
check "no readable invocation cadence: exit 0" rc_is cadence-unreadable 0
check "no readable invocation cadence: reported as INFO, not a pass" says cadence-unreadable "INFO  could not read how often logrotate is invoked"
check "no readable invocation cadence: the closing claim is weakened, not printed as 14 days" says cadence-unreadable "so that is not proven to be 14 days"
check "no readable invocation cadence: the strong claim is withheld" silent cadence-unreadable "a 14-day window"

build cron-only >/dev/null
STUB_CALENDAR="" run_case cron-only --cron-daily="$STUBS/logrotate"
check "cadence read from cron.daily instead: exit 0" rc_is cron-only 0
check "cadence read from cron.daily instead: the source is named" says cron-only "logrotate is invoked once a day ($STUBS/logrotate)"

# SR-06: a stanza in logrotate.conf itself, which the scan used not to read.
build conf-intruder >/dev/null
{
    echo "weekly"
    echo "rotate 4"
    echo "su root adm"
    echo "include $WORK/conf-intruder/logrotate.d"
    cat "$WORK/conf-intruder/reference"
} > "$WORK/conf-intruder/logrotate.conf"
run_case conf-intruder
check "a second stanza inside logrotate.conf: exit 1" rc_is conf-intruder 1
check "a second stanza inside logrotate.conf: the file is named" says conf-intruder "logrotate.conf"

build conf-clean >/dev/null
{
    echo "weekly"
    echo "rotate 4"
    echo "include $WORK/conf-clean/logrotate.d"
} > "$WORK/conf-clean/logrotate.conf"
run_case conf-clean
check "logrotate.conf with globals and an include only: exit 0" rc_is conf-clean 0
check "logrotate.conf with globals and an include only: it is named as scanned" says conf-clean "logrotate.conf naming a path in"

build drifted 7 >/dev/null
run_case drifted
check "retention drifted back to 7: exit 1" rc_is drifted 1
check "retention drifted back to 7: both values named" says drifted "retention is rotate 7; the committed policy is rotate 14"
check "retention drifted back to 7: the dry run disagrees too" says drifted "logrotate -d does not report 14 rotations"

build second-entry >/dev/null
write_entry "$WORK/second-entry/logrotate.d/nginx" "$WORK/second-entry/wwwlogs/*.log" 14 200M "0600 $ME $MY_GROUP" "$ME $MY_GROUP" "$WORK/second-entry/nginx.pid"
run_case second-entry
check "a second entry over the same glob: exit 1" rc_is second-entry 1
check "a second entry over the same glob: the file is named" says second-entry "logrotate.d/nginx"
check "a second entry over the same glob: the race is stated" says second-entry "a second logrotate entry names a path under"

build backup-in-place >/dev/null
cp "$WORK/backup-in-place/logrotate.d/aapanel-www" "$WORK/backup-in-place/logrotate.d/aapanel-www.20261112T000000.bak"
run_case backup-in-place
check "a backup copy left inside logrotate.d: exit 1" rc_is backup-in-place 1
check "a backup copy left inside logrotate.d: named as a second entry" says backup-in-place "aapanel-www.20261112T000000.bak"

build wrong-pid 14 200M "0600 $ME $MY_GROUP" /run/nginx.pid >/dev/null
run_case wrong-pid
check "the distribution pid path: exit 1" rc_is wrong-pid 1
check "the distribution pid path: both paths named" says wrong-pid "postrotate signals /run/nginx.pid; the committed policy signals"

build unreadable-mode 14 200M "0200 $ME $MY_GROUP" >/dev/null
run_case unreadable-mode
check "a create mode the writer cannot read: exit 1" rc_is unreadable-mode 1
check "a create mode the writer cannot read: consequence stated" says unreadable-mode "the account that writes the log cannot read it back"

build foreign-create-user 14 200M "0600 www www" >/dev/null
sed -i "s/^    su .*/    su www www/" "$WORK/foreign-create-user/logrotate.d/aapanel-www"
sed -i "s/^    create .*/    create 0600 www www/;s/^    su .*/    su www www/" "$WORK/foreign-create-user/reference"
run_case foreign-create-user
check "create user that does not own the live logs: exit 1" rc_is foreign-create-user 1
check "create user that does not own the live logs: owner named" says foreign-create-user "which owns the live logs in"

build changed-create 14 200M "0640 www adm" >/dev/null
run_case changed-create
check "aaPanel rewriting create: exit 1" rc_is changed-create 1
check "aaPanel rewriting create: both values named" says changed-create "create is 0640 www adm; the committed policy is create 0600 $ME $MY_GROUP"

build changed-su >/dev/null
sed -i "s/^    su .*/    su daemon daemon/" "$WORK/changed-su/logrotate.d/aapanel-www"
run_case changed-su
check "aaPanel rewriting su: exit 1" rc_is changed-su 1
check "aaPanel rewriting su: both values named" says changed-su "su is daemon daemon; the committed policy is su $ME $MY_GROUP"

build changed-maxsize 14 50M >/dev/null
run_case changed-maxsize
check "aaPanel lowering maxsize: exit 1" rc_is changed-maxsize 1
check "aaPanel lowering maxsize: both values named" says changed-maxsize "size cap is maxsize 50M; the committed policy is maxsize 200M"

build entry-removed >/dev/null
rm "$WORK/entry-removed/logrotate.d/aapanel-www"
run_case entry-removed
check "aaPanel removing the entry: exit 1" rc_is entry-removed 1
check "aaPanel removing the entry: nothing rotates" says entry-removed "nothing committed rotates"
check "aaPanel removing the entry: no further check is claimed" silent entry-removed "  ok "

build duplicate-stanza >/dev/null
cat "$WORK/duplicate-stanza/reference" >> "$WORK/duplicate-stanza/logrotate.d/aapanel-www"
run_case duplicate-stanza
check "two stanzas inside one entry: exit 1" rc_is duplicate-stanza 1
check "two stanzas inside one entry: the race is stated" says duplicate-stanza "stanzas for"

build stub-disagrees >/dev/null
STUB_ROTATIONS=7 run_case stub-disagrees
check "a file saying 14 that logrotate reads as 7: exit 1" rc_is stub-disagrees 1
check "a file saying 14 that logrotate reads as 7: the dry run is the one that fails" says stub-disagrees "logrotate -d does not report 14 rotations"
check "a file saying 14 that logrotate reads as 7: the parsed value still passes" says stub-disagrees "ok    retention is rotate 14"

build unparseable >/dev/null
STUB_ERROR="unknown option 'rotat'" STUB_RC=1 run_case unparseable
check "logrotate refusing the entry: exit 1" rc_is unparseable 1
check "logrotate refusing the entry: its error is quoted" says unparseable "unknown option 'rotat'"

build no-reference >/dev/null
rm "$WORK/no-reference/reference"
run_case no-reference
check "a missing reference: exit 2, not a pass" rc_is no-reference 2
check "a missing reference: nothing was checked" silent no-reference "  ok "

exit "$fail"
