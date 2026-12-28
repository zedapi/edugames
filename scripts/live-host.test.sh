#!/usr/bin/env bash
# Cases for scripts/install-live-host.sh and scripts/verify-live-host.sh in a throwaway root behind stubs.
set -u

cd "$(dirname "$0")/.." || exit 1
REPO="$(pwd)"
[ "$(id -u)" = 0 ] || { echo "live-host.test.sh: needs root, because both scripts do" >&2; exit 2; }
WORK="$(mktemp -d "${TMPDIR:-/tmp}/live-host-test.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT

fail=0
ok() { printf 'ok   %s\n' "$1"; }
bad() { printf 'FAIL %s\n' "$1"; fail=1; }
check() {
    local name="$1"
    shift
    if "$@"; then ok "$name"; else bad "$name"; fi
}
refute() {
    local name="$1"
    shift
    if "$@"; then bad "$name"; else ok "$name"; fi
}

SECRET="fixture-secret-not-real-0123456789"
STUBS="$WORK/stubs"
mkdir -p "$STUBS"
stub() { { echo '#!/usr/bin/env bash'; cat; } > "$STUBS/$1"; chmod +x "$STUBS/$1"; }

stub getent <<'STUB'
[ "$1" = passwd ] && grep "^$2:" "$FAKE_STATE/passwd"
STUB
stub id <<'STUB'
case "$1" in
    -u) [ $# = 1 ] && echo "${FAKE_UID:-0}" || echo 990 ;;
    -Gn) echo "$2${EXTRA_GROUP:+ $EXTRA_GROUP}" ;;
esac
STUB
stub useradd <<'STUB'
echo "useradd $*" >> "$FAKE_STATE/calls"
echo "${*: -1}:x:990:990::/nonexistent:/usr/sbin/nologin" >> "$FAKE_STATE/passwd"
STUB
stub chown <<'STUB'
echo "chown $*" >> "$FAKE_STATE/calls"
STUB
stub stat <<'STUB'
[ "$2" = '%a %U %G' ] || exec /usr/bin/stat "$@"
name="$(basename "$3" .env)"
echo "$(/usr/bin/stat -c %a "$3") root ${ENV_GROUP:-$name}"
STUB
stub systemctl <<'STUB'
echo "systemctl $*" >> "$FAKE_STATE/calls"
case "$1" in
    --global)
        case "$2" in
            is-enabled) grep -qx "$3" "$FAKE_STATE/masked" && echo masked && exit 1; echo enabled ;;
            mask) [ -n "${MASK_FAILS:-}" ] || printf '%s\n' "${@:3}" >> "$FAKE_STATE/masked" ;;
        esac
        ;;
    is-active) cat "$FAKE_STATE/active" ;;
    show)
        case "$3" in
            ActiveState) cat "$FAKE_STATE/active" ;;
            WatchdogUSec) [ "$(cat "$FAKE_STATE/active")" = active ] && echo "${WATCHDOG:-10s}" || echo infinity ;;
            WatchdogTimestampMonotonic) echo "${BEAT:-100}" ;;
            NeedDaemonReload) echo no ;;
            DropInPaths) echo "${DROPIN:-}" ;;
            MainPID) echo 77 ;;
            InvocationID) echo abc ;;
            ControlGroup) echo /live ;;
        esac
        ;;
esac
STUB
stub runuser <<'STUB'
shift 3
case "$*" in
    "test -r "*/shared/.env) [ -n "${ENV_OPEN:-}" ] ;;
    "test -r "*) test -r "$3" ;;
    unshare*) [ -z "${NO_NAMESPACES:-}" ] ;;
    curl*) "$@" ;;
    "env -i "*) echo "$*" >> "$FAKE_STATE/calls"; [ ! -f "$FAKE_STATE/${*: -1}" ] || cat "$FAKE_STATE/${*: -1}" ;;
esac
STUB
stub ffmpeg <<'STUB'
[ -n "${NO_X264:-}" ] || echo " V..... libx264              H.264"
echo " A..... aac                  AAC"
STUB
stub ss <<'STUB'
case "$1" in
    -Hltnp) cat "$FAKE_STATE/listeners" ;;
    -Hxl|-Hxlp) cat "$FAKE_STATE/sockets" ;;
    -Hlunp) cat "$FAKE_STATE/datagrams" ;;
esac
STUB
stub curl <<'STUB'
case "$*" in
    */healthz) [ -z "${SICK:-}" ] && echo "{\"ok\":true,\"phase\":\"idle\"${OLD:-,\"version\":2}}" ;;
    */up) echo "$*" >> "$FAKE_STATE/calls"; [ -z "${SITE_DOWN:-}" ] ;;
    *) out=""; while [ $# -gt 0 ]; do [ "$1" = -o ] && out="$2"; shift; done; cp "$ARCHIVE" "$out" ;;
esac
STUB
stub journalctl <<'STUB'
echo "{\"event\":\"control_contact\",\"result\":\"${CONTACT:-ok}\"}"
STUB
for tool in Xvfb systemd-notify pulseaudio pactl parec; do stub "$tool" < /dev/null; done
stub unzip <<'STUB'
tar -xf "$2" -C "$4"
STUB
stub ldd <<'STUB'
[ -z "${LOST_LIBRARY:-}" ] || echo "	$LOST_LIBRARY => not found"
STUB

SYSTEM_WITHOUT_SOUND="$WORK/system"
mkdir -p "$SYSTEM_WITHOUT_SOUND"
ln -s /usr/bin/* "$SYSTEM_WITHOUT_SOUND/"
rm -f "$SYSTEM_WITHOUT_SOUND/pulseaudio" "$SYSTEM_WITHOUT_SOUND/pactl" "$SYSTEM_WITHOUT_SOUND/parec"

BROWSER="$WORK/browser/chrome-linux64"
mkdir -p "$BROWSER/locales"
printf 'binary' > "$BROWSER/chrome"
printf 'words' > "$BROWSER/locales/uz.pak"
chmod 0755 "$BROWSER/chrome"
ARCHIVE="$WORK/archive"
tar -cf "$ARCHIVE" -C "$WORK/browser" chrome-linux64
export ARCHIVE

CHECKOUT="$WORK/checkout"
mkdir -p "$CHECKOUT/scripts" "$CHECKOUT/deploy/systemd"
cp "$REPO/scripts/live-host-common.sh" "$REPO/scripts/install-live-host.sh" "$REPO/scripts/verify-live-host.sh" "$CHECKOUT/scripts/"
cp "$REPO/deploy/systemd/edugames-live.service" "$CHECKOUT/deploy/systemd/"
. "$REPO/scripts/live-host-common.sh"
sed -i -e "s/^LIVE_CHROMIUM_ARCHIVE_SHA256=.*/LIVE_CHROMIUM_ARCHIVE_SHA256=\"$(sha256sum "$ARCHIVE" | cut -d' ' -f1)\"/" \
    -e "s/^LIVE_CHROMIUM_TREE_SHA256=.*/LIVE_CHROMIUM_TREE_SHA256=\"$(live_tree_sha256 "$BROWSER")\"/" "$CHECKOUT/scripts/live-host-common.sh"

release_files() {
    local file
    for file in "${LIVE_RELEASE_FILES[@]}"; do
        mkdir -p "$1/$(dirname "$file")"
        touch "$1/$file"
    done
}
new_host() {
    HOST="$WORK/$1"
    export FAKE_STATE="$HOST/state" LIVE_HOST_ROOT="$HOST/root"
    mkdir -p "$FAKE_STATE" "$LIVE_HOST_ROOT/etc/systemd/system" "$LIVE_HOST_ROOT/etc/nginx" "$LIVE_HOST_ROOT/etc/edugames-release" "$LIVE_HOST_ROOT/usr/local/bin"
    local base module
    for base in edugames lara-edugames; do
        mkdir -p "$LIVE_HOST_ROOT/www/wwwroot/$base/shared"
        touch "$LIVE_HOST_ROOT/www/wwwroot/$base/shared/.env"
        release_files "$LIVE_HOST_ROOT/www/wwwroot/$base/current"
    done
    mkdir -p "$LIVE_HOST_ROOT/usr/lib/pulse-15/modules"
    for module in "${LIVE_SOUND_MODULES[@]}"; do touch "$LIVE_HOST_ROOT/usr/lib/pulse-15/modules/$module.so"; done
    cp "$STUBS/Xvfb" "$LIVE_HOST_ROOT/usr/local/bin/node"
    echo 'UNITS="edugames-queue.service"' > "$LIVE_HOST_ROOT/etc/edugames-release/edugames.uz.conf"
    echo 'proxy_pass http://127.0.0.1:3100;' > "$LIVE_HOST_ROOT/etc/nginx/site.conf"
    : > "$FAKE_STATE/passwd"; : > "$FAKE_STATE/calls"; : > "$FAKE_STATE/listeners"; : > "$FAKE_STATE/sockets"; : > "$FAKE_STATE/datagrams"; : > "$FAKE_STATE/masked"
    echo inactive > "$FAKE_STATE/active"
}
run() { PATH="$STUBS:$PATH" bash "$CHECKOUT/scripts/$1-live-host.sh" "${@:2}" > "$HOST/out" 2>&1; echo $? > "$HOST/rc"; }
rc_is() { [ "$(cat "$HOST/rc")" = "$1" ]; }
says() { grep -qF -- "$1" "$HOST/out"; }
called() { grep -qF -- "$1" "$FAKE_STATE/calls"; }
set_secret() { sed -i "s/^LIVE_BROADCAST_SECRET=.*/LIVE_BROADCAST_SECRET=$SECRET/" "$LIVE_HOST_ROOT/etc/$1.env"; }
installed() {
    new_host "$1"
    run install --site=edugames.uz --apply
    set_secret edugames-live
}
running() {
    installed "$1"
    echo active > "$FAKE_STATE/active"
    printf 'LISTEN 0 511 127.0.0.1:%s 0.0.0.0:* users:(("node",pid=77,fd=1))\n' 3400 3401 > "$FAKE_STATE/listeners"
    echo 'LISTEN 0 511 127.0.0.1:3100 0.0.0.0:* users:(("node",pid=50,fd=1))' >> "$FAKE_STATE/listeners"
    release_files "$LIVE_HOST_ROOT/proc/77/root/www/wwwroot/edugames/current"
    echo 'u_str LISTEN 0 4096 /tmp/.X11-unix/X97 1 * 0' > "$FAKE_STATE/sockets"
    mkdir -p "$LIVE_HOST_ROOT/proc/77" "$LIVE_HOST_ROOT/proc/78" "$LIVE_HOST_ROOT/sys/fs/cgroup/live"
    printf 'NODE_ENV=production\0' > "$LIVE_HOST_ROOT/proc/77/environ"
    printf 'node\0' > "$LIVE_HOST_ROOT/proc/77/cmdline"
    printf 'Uid:\t990\t990\t990\t990\n' > "$LIVE_HOST_ROOT/proc/77/status"
    printf 'chrome\0--type=renderer\0' > "$LIVE_HOST_ROOT/proc/78/cmdline"
    printf 'NSpid:\t78\t4\t1\nSeccomp:\t2\n' > "$LIVE_HOST_ROOT/proc/78/status"
    printf '77\n78\n' > "$LIVE_HOST_ROOT/sys/fs/cgroup/live/cgroup.procs"
    echo '3000000 1000000' > "$LIVE_HOST_ROOT/sys/fs/cgroup/live/cpu.max"
}
with_sound() {
    running "$1"
    mkdir -p "$LIVE_HOST_ROOT/proc/79"
    printf '/usr/bin/pulseaudio\0-n\0' > "$LIVE_HOST_ROOT/proc/79/cmdline"
    echo 79 >> "$LIVE_HOST_ROOT/sys/fs/cgroup/live/cgroup.procs"
    printf 'PATH=/usr/bin\0PULSE_SERVER=unix:/run/edugames-live/pulse/native\0' > "$LIVE_HOST_ROOT/proc/78/environ"
    printf '1\tlive\tmodule-null-sink.c\n' > "$FAKE_STATE/sinks"
    printf '1\tlive.monitor\tmodule-null-sink.c\n' > "$FAKE_STATE/sources"
    printf '0\tmodule-null-sink\tsink_name=live\n1\tmodule-native-protocol-unix\tsocket=x\n' > "$FAKE_STATE/modules"
}

new_host dry
run verify --site=edugames.uz
check "verify: a host without the feature is reported as not installed" says "not installed on this host"
check "verify: and that is not a pass" rc_is 2
run install --site=edugames.uz
check "install: the default is a dry run" says "dry run, nothing is changed"
check "install: the dry run succeeds" rc_is 0
refute "install: and creates no user" called useradd
refute "install: no environment file" test -e "$LIVE_HOST_ROOT/etc/edugames-live.env"
refute "install: no unit" test -e "$LIVE_HOST_ROOT/etc/systemd/system/edugames-live.service"
refute "install: and no Chromium" test -e "$LIVE_HOST_ROOT/opt"

FAKE_UID=1000 run install --site=edugames.uz --apply
check "install: refuses to run without root" rc_is 2
run install --apply
check "install: refuses to run without a site" rc_is 2
run install --site=example.org --apply
check "install: refuses an unknown site" rc_is 2
NO_X264=1 run install --site=edugames.uz --apply
check "install: an ffmpeg without libx264 stops it" rc_is 1
refute "install: before anything is changed" called useradd

mv "$LIVE_HOST_ROOT/usr/lib/pulse-15" "$HOST/kept"
run install --site=edugames.uz --apply
check "install: a missing sound module stops it" rc_is 1
check "install: and names the package" says "apt-get install --no-install-recommends pulseaudio"
mv "$HOST/kept" "$LIVE_HOST_ROOT/usr/lib/pulse-15"
mv "$STUBS/pactl" "$HOST/pactl"
PATH="$STUBS:$SYSTEM_WITHOUT_SOUND" bash "$CHECKOUT/scripts/install-live-host.sh" --site=edugames.uz --apply > "$HOST/out" 2>&1
check "install: a missing tool is named" says "missing on this host: pactl; nothing was changed"
check "install: with the mask before its package" test "$(grep -E '^  (systemctl|apt-get)' "$HOST/out")" = "  systemctl --global mask pulseaudio.service pulseaudio.socket
  apt-get install --no-install-recommends pulseaudio-utils"
mv "$HOST/pactl" "$STUBS/pactl"
refute "install: and nothing was changed" called "mask"
MASK_FAILS=1 run install --site=edugames.uz --apply
check "install: a mask that does not hold stops it" rc_is 1
: > "$FAKE_STATE/calls"

run install --site=edugames.uz --apply
check "install: apply succeeds" rc_is 0
check "install: masks PulseAudio for ordinary users" called "systemctl --global mask pulseaudio.service pulseaudio.socket"
check "install: the game server of production" grep -qx 'LIVE_GAME_PORT=3100' "$LIVE_HOST_ROOT/etc/edugames-live.env"
check "install: the hosts a match page may load from" grep -qx 'LIVE_PAGE_HOSTS=cdn.edugames.uz' "$LIVE_HOST_ROOT/etc/edugames-live.env"
check "install: creates a system user without a shell or a home" called "useradd --system --user-group --no-create-home --home-dir /nonexistent --shell /usr/sbin/nologin edugames-live"
check "install: Chromium is in place" test -x "$LIVE_HOST_ROOT/opt/edugames-live/chromium-1248/chrome"
check "install: nothing is left of the download" test -z "$(find "$LIVE_HOST_ROOT/opt/edugames-live" -name '.incoming*')"
check "install: the production unit is the committed file" cmp -s "$REPO/deploy/systemd/edugames-live.service" "$LIVE_HOST_ROOT/etc/systemd/system/edugames-live.service"
check "install: systemd is reloaded" called "systemctl daemon-reload"
refute "install: the unit is not enabled" called "systemctl enable"
refute "install: the unit is not started" grep -qE '^systemctl (re)?start' "$FAKE_STATE/calls"
check "install: the secret is left empty" grep -qx 'LIVE_BROADCAST_SECRET=' "$LIVE_HOST_ROOT/etc/edugames-live.env"
check "install: and it says so" says "The shared secret is not set"
check "install: it prints the control address of production" grep -qx 'LIVE_CONTROL_URL=http://127.0.0.1:3401' "$HOST/out"
check "install: and asks for a secret of its own for each site" says "different on"
check "install: production ports" grep -qx 'LIVE_CONTROL_PORT=3401' "$LIVE_HOST_ROOT/etc/edugames-live.env"
check "install: the environment file is 0640" test "$(/usr/bin/stat -c %a "$LIVE_HOST_ROOT/etc/edugames-live.env")" = 640
check "install: and belongs to the service group" called "chown root:edugames-live"

set_secret edugames-live
: > "$FAKE_STATE/calls"
run install --site=edugames.uz --apply
check "install: a second run changes nothing" test "$(grep -c '  did ' "$HOST/out")" = 0
refute "install: and reloads nothing" called daemon-reload
refute "install: and masks nothing again" called "--global mask"
sed -i -e '/^LIVE_GAME_PORT=/d' -e '/^LIVE_PAGE_HOSTS=/d' "$LIVE_HOST_ROOT/etc/edugames-live.env"
run verify --site=edugames.uz
check "verify: an environment file of wave 1 fails" says "LIVE_GAME_PORT, LIVE_PAGE_HOSTS"
run install --site=edugames.uz --apply
check "install: and gains the new keys" test "$(grep -cE '^LIVE_(GAME_PORT|PAGE_HOSTS)=' "$LIVE_HOST_ROOT/etc/edugames-live.env")" = 2
check "install: with its secret kept" grep -qx "LIVE_BROADCAST_SECRET=$SECRET" "$LIVE_HOST_ROOT/etc/edugames-live.env"
refute "install: the secret is never printed" says "$SECRET"

sed -i 's/^LIVE_CONTROL_PORT=.*/LIVE_CONTROL_PORT=9999/' "$LIVE_HOST_ROOT/etc/edugames-live.env"
run install --site=edugames.uz --apply
check "install: a changed port is put back" grep -qx 'LIVE_CONTROL_PORT=3401' "$LIVE_HOST_ROOT/etc/edugames-live.env"
check "install: and the secret is kept" grep -qx "LIVE_BROADCAST_SECRET=$SECRET" "$LIVE_HOST_ROOT/etc/edugames-live.env"
echo 'DB_PASSWORD=visible-value' >> "$LIVE_HOST_ROOT/etc/edugames-live.env"
run install --site=edugames.uz --apply
check "install: a foreign key stops it" rc_is 1
check "install: and is named" says DB_PASSWORD
refute "install: without its value" says visible-value

new_host staging
run install --site=lara.edugames.uz --apply
check "staging: it prints the control address of staging" grep -qx 'LIVE_CONTROL_URL=http://127.0.0.1:3411' "$HOST/out"
STAGING="$LIVE_HOST_ROOT/etc/systemd/system/lara-edugames-live.service"
check "staging: its own unit, user and environment file" grep -qx 'User=lara-edugames-live' "$STAGING"
check "staging: its own environment path" grep -qx 'Environment=LIVE_ENV_FILE=/etc/lara-edugames-live.env' "$STAGING"
check "staging: its own runtime directory" grep -qx 'RuntimeDirectory=lara-edugames-live' "$STAGING"
check "staging: its own release" grep -qx 'WorkingDirectory=/www/wwwroot/lara-edugames/current' "$STAGING"
check "staging: the shared Chromium directory" grep -qx 'ExecPaths=/opt/edugames-live' "$STAGING"
refute "staging: nothing of production is left" grep -qE '/wwwroot/edugames/|/edugames-live\.env|=edugames-live|production\)' "$STAGING"
check "staging: display :98" grep -qx 'LIVE_DISPLAY=:98' "$LIVE_HOST_ROOT/etc/lara-edugames-live.env"
check "staging: ports 3410 and 3411" test "$(grep -cxE 'LIVE_(STAGE_PORT=3410|CONTROL_PORT=3411)' "$LIVE_HOST_ROOT/etc/lara-edugames-live.env")" = 2
check "staging: the game server of staging" grep -qx 'LIVE_GAME_PORT=3110' "$LIVE_HOST_ROOT/etc/lara-edugames-live.env"

new_host tampered
cp "$ARCHIVE" "$WORK/other"
echo x >> "$WORK/other"
ARCHIVE="$WORK/other" run install --site=edugames.uz --apply
check "install: a changed archive is refused" rc_is 1
refute "install: and never put in place" test -e "$LIVE_HOST_ROOT/opt/edugames-live/chromium-1248"
refute "install: and no unit is installed after it" test -e "$LIVE_HOST_ROOT/etc/systemd/system/edugames-live.service"
cp -R "$BROWSER" "$WORK/changed"
echo x >> "$WORK/changed/chrome"
run install --site=edugames.uz --apply --chromium-from="$WORK/changed"
check "install: a changed copy is refused" rc_is 1
cp -R "$BROWSER" "$WORK/linked"
ln -s /etc/passwd "$WORK/linked/extra"
run install --site=edugames.uz --apply --chromium-from="$WORK/linked"
check "install: a copy with a link is refused" rc_is 1
LOST_LIBRARY=libnss3.so run install --site=edugames.uz --apply
check "install: a missing library is named" says libnss3.so
run install --site=edugames.uz --apply --chromium-from="$BROWSER"
check "install: a true copy is accepted" rc_is 0

new_host shell
echo 'edugames-live:x:990:990::/home/x:/bin/bash' > "$FAKE_STATE/passwd"
run install --site=edugames.uz --apply
check "install: a user with a shell stops it" rc_is 1

installed idle
run verify --site=edugames.uz
check "verify: installed and stopped passes" rc_is 0
check "verify: and says the running checks were skipped" says "is inactive; the checks of the running service did not run"
refute "verify: the secret is never printed" says "$SECRET"
check "verify: it asks the site on this host's own address" called "--resolve edugames.uz:443:127.0.0.1 https://edugames.uz/up"
SITE_DOWN=1 run verify --site=edugames.uz
check "verify: a site that does not answer there fails" says "FAIL  https://edugames.uz does not answer on 127.0.0.1:443"
: > "$FAKE_STATE/masked"
run verify --site=edugames.uz
check "verify: PulseAudio that ordinary users can start fails" says "FAIL  PulseAudio is not masked"
printf 'pulseaudio.service\n' > "$FAKE_STATE/masked"
run verify --site=edugames.uz
check "verify: and so does a mask on the service alone" says "FAIL  PulseAudio is not masked"
printf 'pulseaudio.service\npulseaudio.socket\n' > "$FAKE_STATE/masked"
mv "$LIVE_HOST_ROOT/usr/lib/pulse-15" "$HOST/kept"
run verify --site=edugames.uz
check "verify: missing sound modules fail" says "FAIL  missing on this host: module-null-sink module-native-protocol-unix"
mv "$HOST/kept" "$LIVE_HOST_ROOT/usr/lib/pulse-15"
rm "$LIVE_HOST_ROOT/www/wwwroot/edugames/current/realtime/live/waiting/uz.png"
run verify --site=edugames.uz
check "verify: a release without a waiting picture fails" says "FAIL  the active release has no readable realtime/live/waiting/uz.png"
touch "$LIVE_HOST_ROOT/www/wwwroot/edugames/current/realtime/live/waiting/uz.png"
rm "$LIVE_HOST_ROOT/www/wwwroot/edugames/current/realtime/live/sound/audio.mp3"
run verify --site=edugames.uz
check "verify: a release without the waiting music fails" says "FAIL  the active release has no readable realtime/live/sound/audio.mp3"
touch "$LIVE_HOST_ROOT/www/wwwroot/edugames/current/realtime/live/sound/audio.mp3"
run verify --site=edugames.uz
check "verify: and with everything back it passes" rc_is 0
EXTRA_GROUP=www run verify --site=edugames.uz
check "verify: the group www fails" rc_is 1
ENV_OPEN=1 run verify --site=edugames.uz
check "verify: a user who can read the application's environment fails" says "FAIL  edugames-live can read /www/wwwroot/edugames/shared/.env"
ENV_GROUP=www run verify --site=edugames.uz
check "verify: another group on the environment file fails" rc_is 1
NO_NAMESPACES=1 run verify --site=edugames.uz
check "verify: a host without user namespaces fails" rc_is 1
DROPIN=/etc/x.conf run verify --site=edugames.uz
check "verify: a drop-in fails" rc_is 1
echo 'server 127.0.0.1:3401;' > "$LIVE_HOST_ROOT/etc/nginx/leak.conf"
run verify --site=edugames.uz
check "verify: a port in nginx fails" says "FAIL  these files name a port of the supervisor"
rm "$LIVE_HOST_ROOT/etc/nginx/leak.conf"
echo 'UNITS="edugames-live.service"' > "$LIVE_HOST_ROOT/etc/edugames-release/edugames.uz.conf"
run verify --site=edugames.uz
check "verify: a release that would restart the unit fails" rc_is 1
echo 'UNITS=""' > "$LIVE_HOST_ROOT/etc/edugames-release/edugames.uz.conf"
echo failed > "$FAKE_STATE/active"
run verify --site=edugames.uz
check "verify: a failed unit fails" says "FAIL  edugames-live.service is failed"
echo 'LISTEN 0 511 127.0.0.1:3401 0.0.0.0:* users:(("thief",pid=99,fd=1))' > "$FAKE_STATE/listeners"
run verify --site=edugames.uz
check "verify: a process that took the port of a failed unit fails" says "FAIL  port 3401 is taken by another process"
echo inactive > "$FAKE_STATE/active"
run verify --site=edugames.uz
check "verify: and of a stopped unit" says "FAIL  port 3401 is taken by another process"
: > "$FAKE_STATE/listeners"
echo inactive > "$FAKE_STATE/active"
echo 'CPUQuota=900%' >> "$LIVE_HOST_ROOT/etc/systemd/system/edugames-live.service"
run verify --site=edugames.uz
check "verify: a changed unit fails" says "differs from the committed unit"

installed pair
OTHER_ENV="$LIVE_HOST_ROOT/etc/lara-edugames-live.env"
printf 'LIVE_BROADCAST_SECRET="%s"\n' "$SECRET" > "$OTHER_ENV"
run verify --site=edugames.uz
check "verify: one secret for both sites fails" says "FAIL  production and staging share one secret"
check "verify: and that is a failed run" rc_is 1
refute "verify: without the secret" says "$SECRET"
refute "verify: and without its digest" says "$(printf '%s' "$SECRET" | sha256sum | cut -c1-16)"
printf 'LIVE_BROADCAST_SECRET=%s-other\n' "$SECRET" > "$OTHER_ENV"
run verify --site=edugames.uz
check "verify: a secret for each site passes" rc_is 0
echo 'LIVE_BROADCAST_SECRET=' > "$OTHER_ENV"
run verify --site=edugames.uz
check "verify: an empty secret is not compared" says "skip  a secret is empty"

installed files
echo 'LIVE_TEST_OUTPUT=/tmp/x' >> "$LIVE_HOST_ROOT/etc/edugames-live.env"
echo 'c2VjcmV0LXZhbHVl=' >> "$LIVE_HOST_ROOT/etc/edugames-live.env"
run verify --site=edugames.uz
check "verify: a test key in the environment file fails" says "it holds foreign entries: LIVE_TEST_OUTPUT, line 10"
refute "verify: a stray value is reported by its line only" says c2VjcmV0
sed -i -e '/TEST/d' -e '/^c2V/d' -e 's/^LIVE_BROADCAST_SECRET=.*/LIVE_BROADCAST_SECRET=short/' "$LIVE_HOST_ROOT/etc/edugames-live.env"
run verify --site=edugames.uz
check "verify: a short secret fails" says "FAIL  the shared secret"
set_secret edugames-live
echo x >> "$LIVE_HOST_ROOT/opt/edugames-live/chromium-1248/chrome"
run verify --site=edugames.uz
check "verify: a changed Chromium fails" says "has another checksum"

running live
run verify --site=edugames.uz
check "verify: a healthy running service passes" rc_is 0
check "verify: and its page process is in the sandbox" says "1 page process(es) run inside the sandbox"
SICK=1 run verify --site=edugames.uz
check "verify: a silent health address fails" rc_is 1
WATCHDOG=infinity run verify --site=edugames.uz
check "verify: a running service without a watchdog fails" says "FAIL  the loaded unit has no 10 s watchdog"
BEAT=0 run verify --site=edugames.uz
check "verify: a watchdog that was never fed fails" rc_is 1
CONTACT=status_403 run verify --site=edugames.uz
check "verify: a secret the application refuses fails" says "refuses the secret"
printf 'Uid:\t1000\t1000\t1000\t1000\n' > "$LIVE_HOST_ROOT/proc/77/status"
run verify --site=edugames.uz
check "verify: a service under another user fails" says "FAIL  the service does not run as edugames-live"
printf 'Uid:\t990\t990\t990\t990\n' > "$LIVE_HOST_ROOT/proc/77/status"
printf 'NSpid:\t78\nSeccomp:\t0\n' > "$LIVE_HOST_ROOT/proc/78/status"
run verify --site=edugames.uz
check "verify: a page process outside the sandbox fails" says "FAIL  1 process(es) run outside the sandbox"
printf 'NSpid:\t78\t1\nSeccomp:\t2\n' > "$LIVE_HOST_ROOT/proc/78/status"
printf 'LIVE_TEST_NO_SANDBOX=1\0' > "$LIVE_HOST_ROOT/proc/77/environ"
run verify --site=edugames.uz
check "verify: a test variable of the process fails" says "FAIL  a LIVE_TEST_ variable is set"
: > "$LIVE_HOST_ROOT/proc/77/environ"
echo 'u_str LISTEN 0 4096 @/tmp/.X11-unix/X97 1 * 0' > "$FAKE_STATE/sockets"
run verify --site=edugames.uz
check "verify: an abstract display socket fails" says "can be reached from outside"
: > "$FAKE_STATE/sockets"
sed -i 's/127.0.0.1:3401/0.0.0.0:3401/' "$FAKE_STATE/listeners"
run verify --site=edugames.uz
check "verify: a public port fails" says "FAIL  port 3401 is not bound to 127.0.0.1 alone"
sed -i -e 's/0.0.0.0:3401/127.0.0.1:3401/' -e 's/pid=77/pid=99/' "$FAKE_STATE/listeners"
run verify --site=edugames.uz
check "verify: a port of another process fails" says "belongs to another process"

with_sound sound
run verify --site=edugames.uz
check "sound: a broadcast with its private sink passes" rc_is 0
check "sound: the sink was looked at" says "ok    the only sink is the private one"
check "sound: as the service user, at the private socket" called "PULSE_SERVER=unix:/run/edugames-live/pulse/native"
printf '2\tother\tx\n' >> "$FAKE_STATE/sinks"
run verify --site=edugames.uz
check "sound: a second sink fails" says "FAIL  the sinks are: live, other"
: > "$FAKE_STATE/sinks"
run verify --site=edugames.uz
check "sound: a sound server that does not answer fails" says "FAIL  the sinks are:"
with_sound microphone
printf '2\talsa_input.pci\tx\n' >> "$FAKE_STATE/sources"
run verify --site=edugames.uz
check "sound: a microphone among the sources fails" says "FAIL  the sources are: live.monitor, alsa_input.pci"
with_sound network
printf '2\tmodule-native-protocol-tcp\tport=1\n' >> "$FAKE_STATE/modules"
run verify --site=edugames.uz
check "sound: a sound server on the network fails" says "FAIL  the sound server has other modules: module-native-protocol-tcp"
with_sound lost
sed -i '/79/d' "$LIVE_HOST_ROOT/sys/fs/cgroup/live/cgroup.procs"
run verify --site=edugames.uz
check "sound: a browser with sound and no sound server fails" says "FAIL  0 sound servers run"
with_sound foreign
printf 'PULSE_SERVER=unix:/run/user/1000/pulse/native\0' > "$LIVE_HOST_ROOT/proc/78/environ"
run verify --site=edugames.uz
check "sound: another sound server fails" says "FAIL  1 process(es) use another sound server"
with_sound devices
mkdir -p "$LIVE_HOST_ROOT/proc/77/root/dev/snd"
run verify --site=edugames.uz
check "sound: a visible sound device fails" says "FAIL  a sound device or a permitted microphone"
with_sound permitted
printf 'chrome\0--type=renderer\0--use-fake-ui-for-media-stream\0' > "$LIVE_HOST_ROOT/proc/78/cmdline"
run verify --site=edugames.uz
check "sound: a browser that permits the microphone fails" says "FAIL  a sound device or a permitted microphone"

running wave
OLD=" " run verify --site=edugames.uz
check "verify: a service on older code fails" says "FAIL  it runs older code than this checkout; restart"
rm "$LIVE_HOST_ROOT/proc/77/root/www/wwwroot/edugames/current/realtime/lib/live-signing.cjs"
run verify --site=edugames.uz
check "verify: a file the service cannot see fails" says "FAIL  it does not see: realtime/lib/live-signing.cjs"

running period
sed -i '/^CPUQuotaPeriodSec=/d' "$LIVE_HOST_ROOT/etc/systemd/system/edugames-live.service"
echo '300000 100000' > "$LIVE_HOST_ROOT/sys/fs/cgroup/live/cpu.max"
run verify --site=edugames.uz
check "period: the unit of wave 1 fails" rc_is 1
check "period: the missing line is named" says "FAIL  it lacks CPUQuotaPeriodSec=1s"
run install --site=edugames.uz --apply
check "period: the installer adds the line" grep -qx 'CPUQuotaPeriodSec=1s' "$LIVE_HOST_ROOT/etc/systemd/system/edugames-live.service"
check "period: and asks for the restart" says "edugames-live.service is running on its old definition; restart it"
run verify --site=edugames.uz
check "period: without the restart it still fails" says "FAIL  the kernel limits its processor time by '300000 100000'"
echo '3000000 1000000' > "$LIVE_HOST_ROOT/sys/fs/cgroup/live/cpu.max"
run verify --site=edugames.uz
check "period: after the restart it passes" rc_is 0
cp "$CHECKOUT/deploy/systemd/edugames-live.service" "$HOST/unit"
sed -i '/^CPUQuotaPeriodSec=/d' "$CHECKOUT/deploy/systemd/edugames-live.service"
run install --site=edugames.uz --apply
check "period: a checkout without the line is not installed" says "lacks CPUQuotaPeriodSec=1s"
check "period: and the installed unit stays" grep -qx 'CPUQuotaPeriodSec=1s' "$LIVE_HOST_ROOT/etc/systemd/system/edugames-live.service"
cp "$CHECKOUT/deploy/systemd/edugames-live.service" "$LIVE_HOST_ROOT/etc/systemd/system/edugames-live.service"
run verify --site=edugames.uz
check "period: nor accepted when both files lack it" says "FAIL  it lacks CPUQuotaPeriodSec=1s"
cp "$HOST/unit" "$CHECKOUT/deploy/systemd/edugames-live.service"

running doors
printf 'LISTEN 0 1 127.0.0.1:41000 0.0.0.0:* users:(("node",pid=77,fd=9))\n' >> "$FAKE_STATE/listeners"
run verify --site=edugames.uz
check "verify: the one relay port of a broadcast passes" rc_is 0
printf 'LISTEN 0 1 127.0.0.1:41001 0.0.0.0:* users:(("node",pid=77,fd=10))\n' >> "$FAKE_STATE/listeners"
run verify --site=edugames.uz
check "verify: a second one fails" says "FAIL  it also listens on: tcp 127.0.0.1:41001"
sed -i -e '/41001/d' -e 's/127.0.0.1:41000/0.0.0.0:41000/' "$FAKE_STATE/listeners"
run verify --site=edugames.uz
check "verify: a relay port open to the network fails" says "FAIL  it also listens on: tcp 0.0.0.0:41000"
sed -i '/41000/d' "$FAKE_STATE/listeners"
printf 'LISTEN 0 1 127.0.0.1:9222 0.0.0.0:* users:(("chrome",pid=78,fd=9))\n' >> "$FAKE_STATE/listeners"
run verify --site=edugames.uz
check "verify: a port of the browser fails" says "FAIL  it also listens on: tcp 127.0.0.1:9222"
sed -i '/9222/d' "$FAKE_STATE/listeners"
echo 'UNCONN 0 0 0.0.0.0:5353 0.0.0.0:* users:(("chrome",pid=78,fd=9))' > "$FAKE_STATE/datagrams"
run verify --site=edugames.uz
check "verify: an open datagram port fails" says "udp 0.0.0.0:5353"
echo 'UNCONN 0 0 0.0.0.0:5353 0.0.0.0:* users:(("other",pid=778,fd=9))' > "$FAKE_STATE/datagrams"
run verify --site=edugames.uz
check "verify: one of another program does not matter" rc_is 0
echo 'u_str LISTEN 0 4096 @live 1 * 0 users:(("chrome",pid=78,fd=9))' >> "$FAKE_STATE/sockets"
run verify --site=edugames.uz
check "verify: an abstract socket fails" says "unix @live"
sed -i '/@live/d' "$FAKE_STATE/sockets"
printf 'chrome\0--type=renderer\0--remote-debugging-pipe\0' > "$LIVE_HOST_ROOT/proc/78/cmdline"
run verify --site=edugames.uz
check "verify: a debugging pipe passes" rc_is 0
printf 'chrome\0--type=renderer\0--remote-debugging-port=0\0' > "$LIVE_HOST_ROOT/proc/78/cmdline"
run verify --site=edugames.uz
check "verify: a debugging port fails" says "FAIL  1 process(es) have a debugging port"
sed -i '/:3100 /d' "$FAKE_STATE/listeners"
run verify --site=edugames.uz
check "verify: a missing game server fails" says "FAIL  no game server listens on 127.0.0.1:3100"

UNIT="$REPO/deploy/systemd/edugames-live.service"
refute "committed: no release configuration names the unit" grep -rqF edugames-live "$REPO/deploy/release"
refute "committed: nothing disables the sandbox of Chromium" grep -qE 'no-sandbox|LIVE_TEST_' "$UNIT"
for line in Type=notify NotifyAccess=all WatchdogSec=10 WatchdogSignal=SIGKILL KillMode=control-group LimitCORE=0 MemorySwapMax=0 \
    RuntimeDirectoryMode=0700 UMask=0077 NODE_ENV=production CPUQuota=300% CPUQuotaPeriodSec=1s 'RestrictNamespaces=user pid net' 'TemporaryFileSystem=/www:ro'; do
    check "committed: $line" grep -qxE "(Environment=)?$line" "$UNIT"
done

if [ "$fail" -eq 0 ]; then
    echo "live-host: all cases pass"
else
    echo "live-host: cases failed"
fi
exit "$fail"
