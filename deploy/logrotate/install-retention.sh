#!/usr/bin/env bash
set -uo pipefail

usage() {
    cat <<'USAGE'
usage: sudo deploy/logrotate/install-retention.sh [--entry=<file>] [--reference=<file>] [--backup-dir=<dir>] [--dry-run]

Raises the live nginx log-retention window to the one deploy/logrotate/aapanel-www
declares. It rewrites exactly one line of /etc/logrotate.d/aapanel-www — its
`rotate` — and leaves every other byte, including aaPanel's own formatting and
ordering, untouched. aaPanel owns that file; this script never creates it, never
adds a second entry over the same glob, and never rotates anything.

Safe to run twice: a file already at the committed window is reported and left
alone, and no backup is taken when nothing is edited.

  --dry-run    print the one-line diff and run the dry run; install nothing

Exit 0 = the live window matches the committed one. Exit 1 = the edit was
refused. Exit 2 = the script could not run at all; that is not a pass.
USAGE
}

ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/../.." && pwd)"
ENTRY="/etc/logrotate.d/aapanel-www"
REFERENCE="$ROOT/deploy/logrotate/aapanel-www"
# Never inside /etc/logrotate.d: logrotate's default `tabooext` does not skip
# `.bak`, so a backup left there becomes a second entry over the same glob.
BACKUP_DIR="/var/backups/edugames-logrotate"
DRY_RUN=0

for arg in "$@"; do
    case "$arg" in
        --entry=*) ENTRY="${arg#--entry=}" ;;
        --reference=*) REFERENCE="${arg#--reference=}" ;;
        --backup-dir=*) BACKUP_DIR="${arg#--backup-dir=}" ;;
        --dry-run) DRY_RUN=1 ;;
        -h|--help) usage; exit 0 ;;
        *) usage >&2; exit 2 ;;
    esac
done

die() { echo "$1" >&2; exit "${2:-2}"; }

case "$BACKUP_DIR" in
    "$(dirname -- "$ENTRY")"|"$(dirname -- "$ENTRY")"/*)
        die "refusing to back up into $(dirname -- "$ENTRY"): logrotate would read the copy as a second entry"
        ;;
esac

[ -r "$REFERENCE" ] || die "missing or unreadable reference $REFERENCE — run this from a checkout"
command -v logrotate >/dev/null 2>&1 || die "logrotate not on PATH — run this on the origin host"
[ -f "$ENTRY" ] || die "$ENTRY does not exist; aaPanel owns that file and this script does not create it"
[ -w "$ENTRY" ] || die "cannot write $ENTRY — run as root; logrotate -d also needs root to drop privileges itself"

glob_of() {
    awk '
    function strip(s) { sub(/#.*/, "", s); return s }
    { code = strip($0)
      if (code ~ /\{/) { sub(/\{.*/, "", header); n = split(header " " code, p, /[ \t]+/)
                         for (i = 1; i <= n; i++) if (p[i] ~ /^\//) { print p[i]; exit } }
      header = header " " code }
    ' "$1"
}

GLOB="$(glob_of "$REFERENCE")"
[ -n "$GLOB" ] || die "no path specification found in $REFERENCE"

# Prints the `rotate` of the stanza whose path specification contains <glob>,
# or rewrites it to <want> when <want> is set. Brace depth is not counted inside
# a postrotate/prerotate body, where a shell `${...}` would unbalance it.
retention() {
    awk -v glob="$2" -v want="${3:-}" '
    function strip(s) { sub(/#.*/, "", s); return s }
    BEGIN { depth = 0; want_stanza = 0; inscript = 0; header = ""; hits = 0 }
    {
        if (inscript) {
            if (strip($0) ~ /(^|[ \t])endscript([ \t]|$)/) inscript = 0
            if (want != "") print
            next
        }
        code = strip($0)
        if (depth == 0) {
            header = header " " code
            opens = gsub(/\{/, "", code)
            closes = gsub(/\}/, "", code)
            if (opens == 0) { if (want != "") print; next }
            depth = opens - closes
            want_stanza = (index(header, glob) > 0)
            header = ""
            if (want != "") print
            if (depth <= 0) { depth = 0; want_stanza = 0 }
            next
        }
        if (want_stanza && match($0, /^[ \t]*rotate[ \t]+[0-9]+[ \t]*$/)) {
            hits++
            if (want != "") {
                indent = $0
                sub(/rotate.*/, "", indent)
                print indent "rotate " want
            } else {
                value = $0
                sub(/^[ \t]*rotate[ \t]+/, "", value)
                sub(/[ \t]*$/, "", value)
                print value
            }
            next
        }
        if (want != "") print
        if (code ~ /(^|[ \t])(postrotate|prerotate|firstaction|lastaction|preremove)([ \t]|$)/) { inscript = 1; next }
        opens = gsub(/\{/, "", code)
        closes = gsub(/\}/, "", code)
        depth += opens - closes
        if (depth <= 0) { depth = 0; want_stanza = 0 }
    }
    END { if (want == "" && hits != 1) exit 3 }
    ' "$1"
}

WANT="$(retention "$REFERENCE" "$GLOB")" || die "$REFERENCE does not hold exactly one rotate for $GLOB"
HAVE="$(retention "$ENTRY" "$GLOB")" || die "$ENTRY does not hold exactly one rotate for $GLOB; refusing to edit it"

echo "log retention ($ENTRY, pattern $GLOB)"
echo "  committed  rotate $WANT"
echo "  live       rotate $HAVE"

confirm_window() {
    local file="$1" debug line
    debug="$(logrotate -d "$file" 2>&1)" || {
        echo "  logrotate -d $file failed:" >&2
        printf '%s\n' "$debug" | grep -i 'error' >&2
        return 1
    }
    line="$(printf '%s\n' "$debug" | grep -m1 -F "rotating pattern: $GLOB")"
    [ -n "$line" ] || { echo "  logrotate -d $file reports no rotating pattern for $GLOB" >&2; return 1; }
    printf '%s\n' "$line" | grep -qF "($WANT rotations)" || { echo "  logrotate -d: $line" >&2; return 1; }
    echo "  logrotate -d: $line"
}

if [ "$HAVE" = "$WANT" ]; then
    confirm_window "$ENTRY" || exit 1
    echo "Already at rotate $WANT; nothing edited, no backup taken."
    exit 0
fi

CANDIDATE="$(mktemp "${TMPDIR:-/tmp}/aapanel-www.XXXXXX")"
trap 'rm -f "$CANDIDATE"' EXIT
retention "$ENTRY" "$GLOB" "$WANT" > "$CANDIDATE" || { echo "rewrite failed" >&2; exit 1; }

# awk terminates its last line, so an entry aaPanel wrote without a trailing
# newline would come back with one and the single-line guard below would refuse
# a legitimate raise. The file's byte layout is aaPanel's, not ours: match it.
if [ -s "$ENTRY" ] && [ "$(tail -c1 -- "$ENTRY" | wc -l)" -eq 0 ]; then
    TRIMMED="$(cat -- "$CANDIDATE")"
    printf '%s' "$TRIMMED" > "$CANDIDATE"
fi

CHANGED="$(diff "$ENTRY" "$CANDIDATE" | grep -c '^[<>]')"
if [ "$CHANGED" -ne 2 ]; then
    echo "refusing to install: the rewrite changes $CHANGED line(s), not the single rotate line" >&2
    diff "$ENTRY" "$CANDIDATE" >&2
    echo "$ENTRY was not touched and no backup was taken. Raise its rotate line to $WANT by hand after comparing it against $REFERENCE, and report the shape that defeated the rewrite." >&2
    exit 1
fi
diff "$ENTRY" "$CANDIDATE" | sed 's/^/  /'

chmod 0644 "$CANDIDATE"
confirm_window "$CANDIDATE" || exit 1

if [ "$DRY_RUN" = "1" ]; then
    echo "Dry run: $ENTRY left at rotate $HAVE."
    exit 0
fi

mkdir -p "$BACKUP_DIR" || die "cannot create $BACKUP_DIR"
chmod 0700 "$BACKUP_DIR"
BACKUP="$BACKUP_DIR/$(basename -- "$ENTRY").$(date +%Y%m%dT%H%M%S)"
[ -e "$BACKUP" ] && die "$BACKUP already exists"
cp -p -- "$ENTRY" "$BACKUP" || die "backup to $BACKUP failed"
echo "  backup     $BACKUP"

MODE="$(stat -c '%a' -- "$ENTRY")"
OWNER="$(stat -c '%u:%g' -- "$ENTRY")"
install -m "$MODE" -o "${OWNER%%:*}" -g "${OWNER##*:}" -- "$CANDIDATE" "$ENTRY" || {
    echo "install failed; restoring from $BACKUP" >&2
    cp -p -- "$BACKUP" "$ENTRY"
    exit 1
}

if ! confirm_window "$ENTRY"; then
    echo "the installed entry does not report $WANT rotations; restoring from $BACKUP" >&2
    cp -p -- "$BACKUP" "$ENTRY"
    exit 1
fi

echo "Raised $ENTRY from rotate $HAVE to rotate $WANT; backup at $BACKUP."
