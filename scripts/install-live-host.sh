#!/usr/bin/env bash
set -uo pipefail

usage() {
    cat <<'USAGE'
usage: scripts/install-live-host.sh --site=edugames.uz|lara.edugames.uz [--apply] [--chromium-from=<dir>]

Prepares this host for the YouTube Live supervisor of one site: the system user,
the pinned Chromium under /opt/edugames-live, the environment file and the unit.
Without --apply it only prints what it would change.

  --chromium-from=<dir>  copy Chromium from this directory instead of downloading
                         it; the checksum of the copy must match either way

It installs no package, writes no secret, and neither enables nor starts the unit.
Run it as root from a checkout only root can write.

Exit 0 = done, or nothing to do. Exit 1 = a step failed. Exit 2 = it could not run.
USAGE
}

SITE=""
APPLY=0
CHROMIUM_FROM=""
for arg in "$@"; do
    case "$arg" in
        --site=*) SITE="${arg#--site=}" ;;
        --apply) APPLY=1 ;;
        --dry-run) APPLY=0 ;;
        --chromium-from=*) CHROMIUM_FROM="${arg#--chromium-from=}" ;;
        -h|--help) usage; exit 0 ;;
        *) usage >&2; exit 2 ;;
    esac
done

REPO_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
. "$REPO_DIR/scripts/live-host-common.sh" || exit 2
live_site "$SITE" || { usage >&2; exit 2; }
[ "$(id -u)" = 0 ] || { echo "install-live-host: run this as root" >&2; exit 2; }
[ -f "$REPO_DIR/$LIVE_COMMITTED_UNIT" ] || { echo "install-live-host: missing $LIVE_COMMITTED_UNIT" >&2; exit 2; }

WORK="$(mktemp -d)" || exit 2
STAGE=""
trap 'rm -rf -- "$WORK" ${STAGE:+"$STAGE"}' EXIT

die() { echo "install-live-host: $*" >&2; exit 1; }
say() { printf '  %-6s %s\n' "$1" "$2"; }
change() {
    if [ "$APPLY" = 1 ]; then say did "$1"; else say would "$1"; fi
}

echo "YouTube Live host for $SITE ($([ "$APPLY" = 1 ] && echo apply || echo 'dry run, nothing is changed'))"

MISSING=""
for tool in Xvfb ffmpeg curl unzip runuser systemd-notify; do
    command -v "$tool" >/dev/null 2>&1 || MISSING="$MISSING $tool"
done
[ -x "$LIVE_ROOT/usr/local/bin/node" ] || MISSING="$MISSING /usr/local/bin/node"
[ -z "$MISSING" ] || die "missing on this host:$MISSING (Ubuntu packages: xvfb ffmpeg curl unzip); nothing was changed"
ENCODERS="$(ffmpeg -hide_banner -encoders 2>/dev/null)"
for encoder in libx264 aac; do
    grep -qE "^ [A-Z.]+ $encoder " <<< "$ENCODERS" || die "ffmpeg has no $encoder encoder; nothing was changed"
done
say ok "Xvfb, ffmpeg with libx264 and aac, node"
if [ ! -f "$LIVE_ROOT$LIVE_APP_BASE/current/realtime/live-supervisor.cjs" ]; then
    say note "$LIVE_APP_BASE/current carries no live supervisor yet; the unit cannot start before a release that does"
fi

if getent passwd "$LIVE_USER" >/dev/null; then
    PROBLEM="$(live_user_problem)"
    [ -z "$PROBLEM" ] || die "user $LIVE_USER $PROBLEM; correct it by hand"
    say ok "user $LIVE_USER"
else
    if [ "$APPLY" = 1 ]; then
        useradd --system --user-group --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin "$LIVE_USER" ||
            die "cannot create user $LIVE_USER"
    fi
    change "create system user $LIVE_USER without a shell or a home"
fi

fetch_chromium() {
    mkdir -p "$LIVE_ROOT$LIVE_CHROMIUM_HOME" && chmod 0755 "$LIVE_ROOT$LIVE_CHROMIUM_HOME" || return 1
    STAGE="$(mktemp -d "$LIVE_ROOT$LIVE_CHROMIUM_HOME/.incoming.XXXXXX")" || return 1
    if [ -n "$CHROMIUM_FROM" ]; then
        cp -R -- "$CHROMIUM_FROM" "$STAGE/chrome-linux64" || return 1
    else
        curl -fsSL --proto '=https' --max-time 900 -o "$STAGE/archive.zip" "$LIVE_CHROMIUM_URL" || return 1
        printf '%s  %s\n' "$LIVE_CHROMIUM_ARCHIVE_SHA256" "$STAGE/archive.zip" | sha256sum --check --status ||
            { echo "install-live-host: the downloaded archive has another checksum" >&2; return 1; }
        unzip -q "$STAGE/archive.zip" -d "$STAGE" || return 1
    fi
    [ "$(live_tree_sha256 "$STAGE/chrome-linux64")" = "$LIVE_CHROMIUM_TREE_SHA256" ] ||
        { echo "install-live-host: the unpacked Chromium has another checksum" >&2; return 1; }
    chown -R root:root "$STAGE/chrome-linux64" && chmod -R u=rwX,go=rX "$STAGE/chrome-linux64" || return 1
    [ -z "$(live_unsafe_entries "$STAGE/chrome-linux64")" ] ||
        { echo "install-live-host: the unpacked Chromium holds a link or another special entry" >&2; return 1; }
    local libraries
    libraries="$(live_missing_libraries "$STAGE/chrome-linux64/chrome")"
    [ -z "$libraries" ] || { echo "install-live-host: Chromium misses these libraries: ${libraries//$'\n'/ }" >&2; return 1; }
    mv -T -- "$STAGE/chrome-linux64" "$LIVE_ROOT$LIVE_CHROMIUM_DIR"
}

if [ -e "$LIVE_ROOT$LIVE_CHROMIUM_DIR" ]; then
    [ "$(live_tree_sha256 "$LIVE_ROOT$LIVE_CHROMIUM_DIR")" = "$LIVE_CHROMIUM_TREE_SHA256" ] ||
        die "$LIVE_CHROMIUM_DIR has another checksum; move it away by hand and run this again"
    [ -z "$(live_unsafe_entries "$LIVE_ROOT$LIVE_CHROMIUM_DIR")" ] ||
        die "$LIVE_CHROMIUM_DIR holds a link, or an entry another user can change; move it away by hand and run this again"
    say ok "Chromium $LIVE_CHROMIUM_VERSION in $LIVE_CHROMIUM_DIR"
else
    if [ "$APPLY" = 1 ]; then
        fetch_chromium || die "Chromium was not installed"
    fi
    change "install Chromium $LIVE_CHROMIUM_VERSION into $LIVE_CHROMIUM_DIR from ${CHROMIUM_FROM:-$LIVE_CHROMIUM_URL}"
fi

live_managed_env > "$WORK/managed"
if [ -f "$LIVE_ENV_FILE" ]; then
    FOREIGN="$(live_foreign_lines "$LIVE_ENV_FILE")"
    [ -z "$FOREIGN" ] || die "$LIVE_ENV_FILE holds entries that do not belong there: ${FOREIGN//$'\n'/, }; remove them by hand"
fi
STALE=""
[ ! -f "$LIVE_ENV_FILE" ] || STALE="$(live_stale_lines "$LIVE_ENV_FILE")"
if [ -f "$LIVE_ENV_FILE" ] && [ -z "$STALE" ] && [ "$(stat -c '%a %U %G' "$LIVE_ENV_FILE")" = "640 root $LIVE_USER" ]; then
    say ok "$LIVE_ENV_FILE"
else
    if [ "$APPLY" = 1 ]; then
        (
            umask 077
            if [ -f "$LIVE_ENV_FILE" ] && grep -q '^LIVE_BROADCAST_SECRET=' "$LIVE_ENV_FILE"; then
                grep '^LIVE_BROADCAST_SECRET=' "$LIVE_ENV_FILE"
            else
                echo 'LIVE_BROADCAST_SECRET='
            fi > "$LIVE_ENV_FILE.new" && cat "$WORK/managed" >> "$LIVE_ENV_FILE.new"
        ) && chown "root:$LIVE_USER" "$LIVE_ENV_FILE.new" && chmod 0640 "$LIVE_ENV_FILE.new" &&
            mv -fT -- "$LIVE_ENV_FILE.new" "$LIVE_ENV_FILE" || die "cannot write $LIVE_ENV_FILE"
    fi
    change "write $LIVE_ENV_FILE (root:$LIVE_USER 0640)${STALE:+, keys: ${STALE//$'\n'/, }}"
fi

live_render_unit "$REPO_DIR/$LIVE_COMMITTED_UNIT" > "$WORK/unit" || die "cannot render the unit"
if cmp -s "$WORK/unit" "$LIVE_UNIT_FILE"; then
    say ok "$LIVE_UNIT_FILE"
else
    [ ! -f "$LIVE_UNIT_FILE" ] || diff -u "$LIVE_UNIT_FILE" "$WORK/unit" || true
    if [ "$APPLY" = 1 ]; then
        install -m 0644 -o root -g root "$WORK/unit" "$LIVE_UNIT_FILE" || die "cannot write $LIVE_UNIT_FILE"
        systemctl daemon-reload || die "systemctl daemon-reload failed"
    fi
    change "install $LIVE_UNIT_FILE and reload systemd"
    if [ "$(systemctl is-active "$LIVE_UNIT" 2>/dev/null)" = active ]; then
        say note "$LIVE_UNIT is running on its old definition; restart it when no broadcast is on"
    fi
fi

echo
if [ -f "$LIVE_ENV_FILE" ] && live_secret_ready "$LIVE_ENV_FILE"; then
    echo "The shared secret is present in $LIVE_ENV_FILE."
else
    echo "The shared secret is not set. Open $LIVE_ENV_FILE in an editor and give LIVE_BROADCAST_SECRET"
    echo "the same value as in the application's own environment file."
fi
echo "The secret must be a new value of 32 characters or more, used for nothing else, and different on"
echo "edugames.uz and lara.edugames.uz. $LIVE_APP_BASE/shared/.env also needs exactly this line:"
echo "LIVE_CONTROL_URL=http://127.0.0.1:$LIVE_CONTROL_PORT"
echo "$LIVE_UNIT was neither enabled nor started. Check with: bash scripts/verify-live-host.sh --site=$SITE"
