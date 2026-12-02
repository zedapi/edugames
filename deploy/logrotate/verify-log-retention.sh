#!/usr/bin/env bash
set -u

usage() {
    cat <<'USAGE'
usage: deploy/logrotate/verify-log-retention.sh [--entry=<file>] [--dir=<logrotate.d>] [--conf=<logrotate.conf>] [--reference=<file>] [--log-dir=<dir>] [--timer=<unit>] [--cron-daily=<path>]

Checks that this host still rotates /www/wwwlogs/*.log the way
deploy/logrotate/aapanel-www says it does. The expected values are read from
that reference file, not listed here, so changing the policy is one edit.

  frequency    the live rotation frequency equals the reference's. `rotate 14`
               alone is 14 generations, not 14 days: the same count under
               `weekly` is 98 days, and under no frequency at all `maxsize` is
               the only trigger (SR-01)
  retention    the live `rotate` equals the reference's
  size cap     the live `maxsize` equals the reference's
  create       the live `create` mode, user and group equal the reference's, and
               the mode leaves the log readable and writable by the account that
               writes it (the owner of the live logs, when that is readable)
  su           the live `su` user and group equal the reference's
  postrotate   the live pid path equals the reference's and exists
  single entry no other logrotate entry under the directory, and none in
               logrotate.conf itself, names a path under the log directory —
               two entries over one glob race and the surviving archive is
               non-deterministic
  cadence      logrotate is invoked at most once a day. `maxsize` rotates before
               the frequency interval, so a second invocation in one day would
               make N generations fewer than N days
  dry run      `logrotate -d` parses the entry and reports both the expected
               interval and the expected generation count

THIS SCRIPT ONLY WORKS ON THE ORIGIN HOST: it reads the host's own logrotate
configuration, and there is no remote probe that proves a retention window.
aaPanel owns /etc/logrotate.d/aapanel-www and may rewrite it on upgrade, which
is what this script is for; run it after any aaPanel update.

Exit 0 = every check holds. Exit 1 = at least one does not.
Exit 2 = the check could not run at all; that is not a pass.
USAGE
}

ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)"
ENTRY="/etc/logrotate.d/aapanel-www"
DIR="/etc/logrotate.d"
CONF="/etc/logrotate.conf"
REFERENCE="$ROOT/deploy/logrotate/aapanel-www"
LOG_DIR=""
TIMER="logrotate.timer"
CRON_DAILY="/etc/cron.daily/logrotate"

for arg in "$@"; do
    case "$arg" in
        --entry=*) ENTRY="${arg#--entry=}" ;;
        --dir=*) DIR="${arg#--dir=}" ;;
        --conf=*) CONF="${arg#--conf=}" ;;
        --timer=*) TIMER="${arg#--timer=}" ;;
        --cron-daily=*) CRON_DAILY="${arg#--cron-daily=}" ;;
        --reference=*) REFERENCE="${arg#--reference=}" ;;
        --log-dir=*) LOG_DIR="${arg#--log-dir=}" ;;
        -h|--help) usage; exit 0 ;;
        *) usage >&2; exit 2 ;;
    esac
done

FAILURES=0
fail() { echo "  FAIL  $1"; FAILURES=$((FAILURES + 1)); }
pass() { echo "  ok    $1"; }
info() { echo "  INFO  $1"; }

# Walks a logrotate file. mode=stanza prints "@@" and then every line of each
# stanza whose path specification contains <glob>; mode=headers prints every
# absolute path specification. Comments are stripped and brace depth is not
# counted inside a postrotate/prerotate script body, where a shell `${...}`
# would otherwise unbalance it.
scan() {
    awk -v mode="$1" -v glob="${3:-}" '
    function strip(s) { sub(/#.*/, "", s); return s }
    BEGIN { depth = 0; want = 0; inscript = 0; header = "" }
    {
        if (inscript) {
            if (strip($0) ~ /(^|[ \t])endscript([ \t]|$)/) inscript = 0
            if (mode == "stanza" && want) print
            next
        }
        code = strip($0)
        if (depth == 0) {
            # Only path-like tokens join the path specification, so a global
            # option or an `include` line in logrotate.conf is never attributed
            # to the next stanza.
            n = split(code, parts, /[ \t]+/)
            if (parts[1] != "include") {
                for (i = 1; i <= n; i++) if (parts[i] ~ /^["\/]/) header = header " " parts[i]
            }
            opens = gsub(/\{/, "", code)
            closes = gsub(/\}/, "", code)
            if (opens == 0) next
            depth = opens - closes
            want = (glob != "" && index(header, glob) > 0)
            if (mode == "headers") {
                n = split(header, parts, /[ \t]+/)
                for (i = 1; i <= n; i++) if (parts[i] ~ /^\//) print parts[i]
            }
            if (mode == "stanza" && want) print "@@"
            header = ""
            if (depth <= 0) { depth = 0; want = 0 }
            next
        }
        if (code ~ /(^|[ \t])(postrotate|prerotate|firstaction|lastaction|preremove)([ \t]|$)/) {
            inscript = 1
            if (mode == "stanza" && want) print
            next
        }
        if (mode == "stanza" && want) print
        opens = gsub(/\{/, "", code)
        closes = gsub(/\}/, "", code)
        depth += opens - closes
        if (depth <= 0) { depth = 0; want = 0 }
    }' "$2"
}

directive() {
    printf '%s\n' "$2" | sed -n "s/^[[:space:]]*$1[[:space:]]\{1,\}\(.*[^[:space:]]\)[[:space:]]*$/\1/p" | head -1
}

frequency() {
    printf '%s\n' "$1" | awk '
    $1 == "hourly" || $1 == "daily" || $1 == "weekly" || $1 == "monthly" || $1 == "yearly" {
        line = $0
        sub(/^[ \t]+/, "", line)
        sub(/[ \t]+$/, "", line)
        print line
        exit
    }'
}

pid_path() {
    printf '%s\n' "$1" | grep -oE '/[^ "'"'"'$()]*nginx\.pid' | head -1
}

[ -r "$REFERENCE" ] || { echo "missing or unreadable reference $REFERENCE — run this from a checkout" >&2; exit 2; }
command -v awk >/dev/null 2>&1 || { echo "awk not on PATH" >&2; exit 2; }

GLOB="$(scan headers "$REFERENCE" | head -1)"
[ -n "$GLOB" ] || { echo "no path specification found in $REFERENCE" >&2; exit 2; }
[ -n "$LOG_DIR" ] || LOG_DIR="$(dirname -- "$GLOB")"

WANT="$(scan stanza "$REFERENCE" "$GLOB")"
WANT_FREQ="$(frequency "$WANT")"
WANT_ROTATE="$(directive rotate "$WANT")"
WANT_MAXSIZE="$(directive maxsize "$WANT")"
WANT_CREATE="$(directive create "$WANT")"
WANT_SU="$(directive su "$WANT")"
WANT_PID="$(pid_path "$WANT")"

for pair in "frequency:$WANT_FREQ" "rotate:$WANT_ROTATE" "maxsize:$WANT_MAXSIZE" "create:$WANT_CREATE" "su:$WANT_SU" "pid:$WANT_PID"; do
    if [ -z "${pair#*:}" ]; then
        echo "$REFERENCE declares no ${pair%%:*} for $GLOB; nothing to compare against" >&2
        exit 2
    fi
done

echo "nginx log retention ($ENTRY, pattern $GLOB)"
info "reference $REFERENCE: $WANT_FREQ, rotate $WANT_ROTATE, maxsize $WANT_MAXSIZE, create $WANT_CREATE, su $WANT_SU"

if [ ! -r "$ENTRY" ]; then
    fail "$ENTRY is missing or unreadable — nothing committed rotates $GLOB"
    echo
    echo "$FAILURES log-retention check(s) failed."
    exit 1
fi

LIVE="$(scan stanza "$ENTRY" "$GLOB")"
STANZAS="$(printf '%s\n' "$LIVE" | grep -c '^@@')"

if [ "$STANZAS" -eq 0 ]; then
    fail "$ENTRY has no stanza for $GLOB"
elif [ "$STANZAS" -gt 1 ]; then
    fail "$ENTRY has $STANZAS stanzas for $GLOB; they race each other"
fi

if [ "$STANZAS" -eq 1 ]; then
    LIVE_FREQ="$(frequency "$LIVE")"
    LIVE_ROTATE="$(directive rotate "$LIVE")"
    LIVE_MAXSIZE="$(directive maxsize "$LIVE")"
    LIVE_CREATE="$(directive create "$LIVE")"
    LIVE_SU="$(directive su "$LIVE")"
    LIVE_PID="$(pid_path "$LIVE")"

    if [ "$LIVE_FREQ" = "$WANT_FREQ" ]; then
        pass "frequency is $LIVE_FREQ"
    elif [ -z "$LIVE_FREQ" ]; then
        fail "no rotation frequency at all; maxsize is then the only trigger and $WANT_ROTATE generations are not $WANT_ROTATE days. The committed policy is $WANT_FREQ"
    else
        fail "frequency is $LIVE_FREQ; the committed policy is $WANT_FREQ, so $WANT_ROTATE generations are not $WANT_ROTATE days"
    fi

    if [ "$LIVE_ROTATE" = "$WANT_ROTATE" ]; then
        pass "retention is rotate $LIVE_ROTATE"
    else
        fail "retention is rotate ${LIVE_ROTATE:-unset}; the committed policy is rotate $WANT_ROTATE"
    fi

    if [ "$LIVE_MAXSIZE" = "$WANT_MAXSIZE" ]; then
        pass "size cap is maxsize $LIVE_MAXSIZE"
    else
        fail "size cap is maxsize ${LIVE_MAXSIZE:-unset}; the committed policy is maxsize $WANT_MAXSIZE"
    fi

    if [ "$LIVE_CREATE" = "$WANT_CREATE" ]; then
        pass "create is $LIVE_CREATE"
    else
        fail "create is ${LIVE_CREATE:-unset}; the committed policy is create $WANT_CREATE"
    fi

    if [ "$LIVE_SU" = "$WANT_SU" ]; then
        pass "su is $LIVE_SU"
    else
        fail "su is ${LIVE_SU:-unset}; the committed policy is su $WANT_SU"
    fi

    MODE="$(printf '%s\n' "$LIVE_CREATE" | awk '{print $1}')"
    CREATE_USER="$(printf '%s\n' "$LIVE_CREATE" | awk '{print $2}')"
    OWNER_DIGIT="$(printf '%s' "${MODE: -3:1}")"
    case "$OWNER_DIGIT" in
        6|7) pass "create mode $MODE keeps the log readable and writable by its owner" ;;
        *) fail "create mode ${MODE:-unset} does not give its owner read and write; the account that writes the log cannot read it back" ;;
    esac

    if [ -d "$LOG_DIR" ] && [ -r "$LOG_DIR" ]; then
        WRITER="$(find "$LOG_DIR" -maxdepth 1 -name '*.log' -printf '%u\n' 2>/dev/null | sort | uniq -c | sort -rn | head -1 | awk '{print $2}')"
        if [ -z "$WRITER" ]; then
            info "no *.log in $LOG_DIR to read an owner from; create user not cross-checked"
        elif [ "$WRITER" = "$CREATE_USER" ]; then
            pass "create user $CREATE_USER owns the live logs in $LOG_DIR"
        else
            fail "create user ${CREATE_USER:-unset} is not $WRITER, which owns the live logs in $LOG_DIR"
        fi
    else
        info "$LOG_DIR not readable here; create user not cross-checked against the live logs"
    fi

    if [ "$LIVE_PID" = "$WANT_PID" ]; then
        if [ -e "$LIVE_PID" ]; then
            pass "postrotate signals $LIVE_PID"
        else
            fail "postrotate signals $LIVE_PID, which does not exist; nginx never reopens its log files"
        fi
    else
        fail "postrotate signals ${LIVE_PID:-nothing}; the committed policy signals $WANT_PID"
    fi
fi

if [ -d "$DIR" ]; then
    INTRUDERS=""
    SCANNED="$DIR"
    for FILE in "$DIR"/* "$CONF"; do
        [ -f "$FILE" ] || continue
        [ "$FILE" = "$ENTRY" ] && continue
        if scan headers "$FILE" | grep -qF -- "$LOG_DIR/"; then
            INTRUDERS="$INTRUDERS $FILE"
        fi
    done
    [ -f "$CONF" ] && SCANNED="$DIR and $CONF"
    if [ -n "$INTRUDERS" ]; then
        fail "a second logrotate entry names a path under $LOG_DIR:$INTRUDERS"
    else
        pass "$ENTRY is the only entry in $SCANNED naming a path in $LOG_DIR"
    fi
else
    info "$DIR is not a directory; the single-entry check did not run"
fi

ONCE_A_DAY=0
CALENDAR=""
if command -v systemctl >/dev/null 2>&1; then
    CALENDAR="$(systemctl show "$TIMER" -p TimersCalendar --value 2>/dev/null || true)"
fi
if [ -n "$CALENDAR" ]; then
    # One run a day is either `OnCalendar=daily` or one fixed time on every date.
    if printf '%s\n' "$CALENDAR" | grep -qE 'OnCalendar=(daily|\*-\*-\* [0-9]{2}:[0-9]{2}:[0-9]{2})( |;|$)'; then
        ONCE_A_DAY=1
        pass "logrotate is invoked once a day ($TIMER: $(printf '%s\n' "$CALENDAR" | sed -n 's/.*\(OnCalendar=[^;}]*\).*/\1/p' | head -1 | sed 's/[[:space:]]*$//'))"
    else
        fail "$TIMER is not a once-a-day calendar ($CALENDAR); maxsize rotates before the interval, so $WANT_ROTATE generations can be fewer than $WANT_ROTATE days"
    fi
elif [ -x "$CRON_DAILY" ]; then
    ONCE_A_DAY=1
    pass "logrotate is invoked once a day ($CRON_DAILY)"
else
    info "could not read how often logrotate is invoked (no $TIMER calendar, no $CRON_DAILY); $WANT_ROTATE generations is then not proven to be $WANT_ROTATE days"
fi

# logrotate prints the frequency it parsed as an interval, which is the one
# reading of the entry that does not come from this script's own parser.
case "$WANT_FREQ" in
    hourly) WANT_INTERVAL="after 1 hours" ;;
    daily) WANT_INTERVAL="after 1 days" ;;
    *) WANT_INTERVAL="$WANT_FREQ" ;;
esac

if command -v logrotate >/dev/null 2>&1; then
    DEBUG="$(logrotate -d "$ENTRY" 2>&1)"
    RC=$?
    PATTERN="$(printf '%s\n' "$DEBUG" | grep -m1 -F "rotating pattern: $GLOB")"
    if [ "$RC" -ne 0 ]; then
        fail "logrotate -d $ENTRY exited $RC: $(printf '%s\n' "$DEBUG" | grep -m1 -i 'error' || echo 'no error line')"
    elif [ -z "$PATTERN" ]; then
        fail "logrotate -d $ENTRY reports no rotating pattern for $GLOB"
    elif ! printf '%s\n' "$PATTERN" | grep -qF "$WANT_INTERVAL"; then
        fail "logrotate -d does not read the entry as '$WANT_INTERVAL': $PATTERN"
    elif printf '%s\n' "$PATTERN" | grep -qF "($WANT_ROTATE rotations)"; then
        pass "logrotate -d: $PATTERN"
    else
        fail "logrotate -d does not report $WANT_ROTATE rotations: $PATTERN"
    fi
else
    info "logrotate not on PATH; the dry run did not confirm the parsed window"
fi

echo
if [ "$FAILURES" -gt 0 ]; then
    echo "$FAILURES log-retention check(s) failed."
    exit 1
fi
if [ "$ONCE_A_DAY" = "1" ]; then
    echo "nginx logs in $LOG_DIR are rotated $WANT_FREQ by one entry, invoked once a day, keeping $WANT_ROTATE generations: a $WANT_ROTATE-day window."
else
    echo "nginx logs in $LOG_DIR are rotated $WANT_FREQ by one entry, keeping $WANT_ROTATE generations; how often logrotate is invoked was not read, so that is not proven to be $WANT_ROTATE days."
fi
