#!/usr/bin/env bash
set -u

cd "$(dirname "$0")/../.." || exit 1
SCRIPT="$(pwd)/deploy/logrotate/install-retention.sh"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/install-retention-test.XXXXXX")"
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

cat > "$STUBS/logrotate" <<'STUB'
#!/usr/bin/env bash
entry="${!#}"
if [ -n "${STUB_ERROR:-}" ]; then
    echo "error: $STUB_ERROR"
    exit "${STUB_RC:-1}"
fi
glob="$(awk '/\{/ { for (i = 1; i <= NF; i++) if ($i ~ /^\//) { print $i; exit } }' "$entry")"
rotations="${STUB_ROTATIONS:-$(awk '$1 == "rotate" { print $2; exit }' "$entry")}"
echo "rotating pattern: $glob  after 1 days ($rotations rotations)"
exit "${STUB_RC:-0}"
STUB
chmod +x "$STUBS/logrotate"

write_entry() {
    local out="$1" glob="$2" rotate="$3"
    cat > "$out" <<ENTRY
$glob {
    daily
    rotate $rotate
    maxsize 200M
    compress
    delaycompress
    missingok
    notifempty
    create 0600 www www
    su www www
    sharedscripts
    postrotate
        [ -f /www/server/nginx/logs/nginx.pid ] && kill -USR1 \$(cat /www/server/nginx/logs/nginx.pid) || true
    endscript
}
ENTRY
}

build() {
    local name="$1" rotate="${2:-7}"
    local base="$WORK/$name"
    mkdir -p "$base/logrotate.d" "$base/backups"
    write_entry "$base/reference" "/www/wwwlogs/*.log" 14
    write_entry "$base/logrotate.d/aapanel-www" "/www/wwwlogs/*.log" "$rotate"
    cp "$base/logrotate.d/aapanel-www" "$base/original"
    printf '%s' "$base"
}

run_case() {
    local name="$1"
    shift
    local base="$WORK/$name"
    PATH="$STUBS:$PATH" bash "$SCRIPT" \
        --entry="$base/logrotate.d/aapanel-www" \
        --reference="$base/reference" \
        --backup-dir="$base/backups" \
        "$@" >> "$base/out" 2>&1
    echo $? >> "$base/rc"
}

rc_log() { cat "$WORK/$1/rc" | tr '\n' ' '; }
rc_is() { [ "$(rc_log "$1")" = "$2 " ]; }
rc_all() { [ "$(rc_log "$1")" = "$2" ]; }
says() { grep -qF -- "$2" "$WORK/$1/out"; }
silent() { ! grep -qF -- "$2" "$WORK/$1/out"; }
live_rotate() { awk '$1 == "rotate" { print $2; exit }' "$WORK/$1/logrotate.d/aapanel-www"; }
rotate_is() { [ "$(live_rotate "$1")" = "$2" ]; }
backups() { find "$WORK/$1/backups" -type f | wc -l | tr -d ' '; }
backups_are() { [ "$(backups "$1")" = "$2" ]; }
no_trailing_newline() { [ "$(tail -c1 "$WORK/$1/logrotate.d/aapanel-www" | wc -l)" = "0" ]; }
only_rotate_changed() {
    diff "$WORK/$1/original" "$WORK/$1/logrotate.d/aapanel-www" > "$WORK/$1/diff"
    [ "$(grep -c '^[<>]' "$WORK/$1/diff")" = "2" ] &&
        grep -q '^< *rotate 7$' "$WORK/$1/diff" &&
        grep -q '^> *rotate 14$' "$WORK/$1/diff"
}

build raise >/dev/null
run_case raise
check "raising 7 to 14: exit 0" rc_is raise 0
check "raising 7 to 14: the live file now says 14" rotate_is raise 14
check "raising 7 to 14: no other line moved or changed" only_rotate_changed raise
check "raising 7 to 14: exactly one backup" backups_are raise 1
check "raising 7 to 14: the backup path is reported" says raise "backup     $WORK/raise/backups/aapanel-www."
check "raising 7 to 14: the backup holds the pre-edit file" \
    cmp -s "$WORK/raise/original" "$(find "$WORK/raise/backups" -type f | head -1)"
check "raising 7 to 14: the dry run is quoted" says raise "(14 rotations)"

run_case raise
check "run twice: still exit 0" rc_all raise "0 0 "
check "run twice: the second run takes no second backup" backups_are raise 1
check "run twice: the second run says it edited nothing" says raise "Already at rotate 14; nothing edited, no backup taken."
check "run twice: the file is still 14" rotate_is raise 14

# SR-03/SR-05: awk terminates its last line, so an entry aaPanel wrote without a
# trailing newline used to come back one line longer and the single-line guard
# refused a legitimate raise. The byte layout is aaPanel's and must survive.
build no-trailing-newline >/dev/null
truncate -s -1 "$WORK/no-trailing-newline/logrotate.d/aapanel-www"
cp "$WORK/no-trailing-newline/logrotate.d/aapanel-www" "$WORK/no-trailing-newline/original"
run_case no-trailing-newline
check "an entry with no trailing newline: exit 0" rc_is no-trailing-newline 0
check "an entry with no trailing newline: raised to 14" rotate_is no-trailing-newline 14
check "an entry with no trailing newline: no other line moved or changed" only_rotate_changed no-trailing-newline
check "an entry with no trailing newline: the missing newline is not added back" no_trailing_newline no-trailing-newline
check "an entry with no trailing newline: exactly one backup" backups_are no-trailing-newline 1
check "an entry with no trailing newline: never refused" silent no-trailing-newline "refusing to install"

build dry 7 >/dev/null
run_case dry --dry-run
check "dry run: exit 0" rc_is dry 0
check "dry run: the file is untouched" rotate_is dry 7
check "dry run: no backup written" backups_are dry 0
check "dry run: the one-line diff is shown" says dry ">     rotate 14"

build refused-by-logrotate >/dev/null
STUB_ERROR="unknown option" STUB_RC=1 run_case refused-by-logrotate
check "logrotate refusing the candidate: exit 1" rc_is refused-by-logrotate 1
check "logrotate refusing the candidate: the file is untouched" rotate_is refused-by-logrotate 7
check "logrotate refusing the candidate: nothing was backed up" backups_are refused-by-logrotate 0

build candidate-disagrees >/dev/null
STUB_ROTATIONS=9 run_case candidate-disagrees
check "logrotate reading a window the file does not state: exit 1" rc_is candidate-disagrees 1
check "logrotate reading a window the file does not state: the file is untouched" rotate_is candidate-disagrees 7
check "logrotate reading a window the file does not state: nothing was backed up" backups_are candidate-disagrees 0

build two-stanzas >/dev/null
cat "$WORK/two-stanzas/reference" >> "$WORK/two-stanzas/logrotate.d/aapanel-www"
run_case two-stanzas
check "an entry holding two rotate lines for the glob: exit 2" rc_is two-stanzas 2
check "an entry holding two rotate lines for the glob: it refuses to edit" says two-stanzas "refusing to edit it"
check "an entry holding two rotate lines for the glob: the file is untouched" rotate_is two-stanzas 7

build backup-inside >/dev/null
PATH="$STUBS:$PATH" bash "$SCRIPT" \
    --entry="$WORK/backup-inside/logrotate.d/aapanel-www" \
    --reference="$WORK/backup-inside/reference" \
    --backup-dir="$WORK/backup-inside/logrotate.d" \
    > "$WORK/backup-inside/out" 2>&1
echo $? > "$WORK/backup-inside/rc"
check "a backup directory inside logrotate.d: exit 2" rc_is backup-inside 2
check "a backup directory inside logrotate.d: the race is named" says backup-inside "logrotate would read the copy as a second entry"
check "a backup directory inside logrotate.d: the file is untouched" rotate_is backup-inside 7

build absent >/dev/null
rm "$WORK/absent/logrotate.d/aapanel-www"
run_case absent
check "an entry aaPanel no longer has: exit 2" rc_is absent 2
check "an entry aaPanel no longer has: the script does not create it" says absent "does not create it"
check "an entry aaPanel no longer has: nothing was written" \
    test ! -e "$WORK/absent/logrotate.d/aapanel-www"

build unwritable >/dev/null
chmod 0444 "$WORK/unwritable/logrotate.d/aapanel-www"
if [ -w "$WORK/unwritable/logrotate.d/aapanel-www" ]; then
    ok "an unwritable entry: skipped, this test runs as root"
else
    run_case unwritable
    check "an unwritable entry: exit 2" rc_is unwritable 2
    check "an unwritable entry: it asks for root" says unwritable "run as root"
fi

exit "$fail"
