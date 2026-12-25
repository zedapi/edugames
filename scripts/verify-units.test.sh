#!/usr/bin/env bash
# Cases for scripts/verify-units.sh. Each case builds a throwaway checkout with
# its own deploy/systemd and deploy/release, and answers the script through a
# systemctl stub, so nothing here depends on the host's real units.
set -u

cd "$(dirname "$0")/.." || exit 1
REPO="$(pwd)"
SCRIPT="$REPO/scripts/verify-units.sh"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/verify-units-test.XXXXXX")"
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
cat > "$STUBS/systemctl" <<'STUB'
#!/usr/bin/env bash
# STATES holds one "<unit> <active> <enabled> <env>" line per unit.
unit="${*: -1}"
# Exact first field: an unanchored match answers "app-queue.service" from a
# "lara-app-queue.service" line, which hides every prefix defect.
line="$(awk -v u="$unit" '$1 == u { print; exit }' "$STATES")"
case "$1" in
    is-active)  [ -n "$line" ] || { echo inactive; exit 3; }; echo "$line" | cut -d' ' -f2 ;;
    is-enabled) [ -n "$line" ] || { echo disabled; exit 1; }; echo "$line" | cut -d' ' -f3 ;;
    show)
        case "$*" in
            *ProtectSystem*)
                grep -qxF "$unit" "$STATES.open" 2>/dev/null || { printf 'NoNewPrivileges=yes\nPrivateTmp=yes\nProtectSystem=%s\n' "${PROTECT:-full}"; exit 0; }
                printf 'NoNewPrivileges=no\nPrivateTmp=no\nProtectSystem=no\n'
                ;;
            *) [ -n "$line" ] || exit 0; echo "Environment=$(echo "$line" | cut -d' ' -f4-)" ;;
        esac
        ;;
esac
STUB
chmod +x "$STUBS/systemctl"

unit_file() {
    local path="$1" type="${2:-simple}"
    cat > "$path" <<UNIT
[Unit]
Description=test unit

[Service]
Type=$type
ExecStart=/bin/true

[Install]
WantedBy=multi-user.target
UNIT
}

# A checkout with four committed services (one of them oneshot with a timer)
# and two release configs: one unprefixed, one `lara-`-prefixed like staging.
build_root() {
    local root="$WORK/$1"
    mkdir -p "$root/scripts" "$root/deploy/systemd" "$root/deploy/release"
    cp "$SCRIPT" "$root/scripts/verify-units.sh"
    unit_file "$root/deploy/systemd/app-queue.service"
    unit_file "$root/deploy/systemd/app-game-online.service"
    unit_file "$root/deploy/systemd/app-backup.service" oneshot
    unit_file "$root/deploy/systemd/app-backup.timer"
    cat > "$root/deploy/release/prod.conf" <<'CONF'
UNITS="app-queue.service app-game-online.service"
ONESHOT_UNITS="app-backup.service"
CONF
    cat > "$root/deploy/release/staging.conf" <<'CONF'
UNITS="lara-app-queue.service lara-app-game-online.service"
ONESHOT_UNITS=""
CONF
    echo "$root"
}

OPEN_UNITS=""

run_case() {
    local name="$1" root="$2" states="$3"
    shift 3
    local dir="$WORK/out-$name"
    mkdir -p "$dir"
    printf '%s\n' "$states" > "$dir/states"
    printf '%s\n' $OPEN_UNITS > "$dir/states.open"
    PROTECT="${PROTECT:-full}" STATES="$dir/states" PATH="$STUBS:$PATH" sh "$root/scripts/verify-units.sh" "$@" > "$dir/out" 2>&1
    echo $? > "$dir/rc"
}

rc_is() { [ "$(cat "$WORK/out-$1/rc")" = "$2" ]; }
says() { grep -qF -- "$2" "$WORK/out-$1/out"; }
denies() { ! grep -qF -- "$2" "$WORK/out-$1/out"; }

ROOT="$(build_root repo)"

ALL_GREEN='app-queue.service active enabled
app-game-online.service active enabled TZ=Asia/Tashkent
app-backup.timer active enabled'

run_case default-green "$ROOT" "$ALL_GREEN"
check "default: every committed unit active and enabled passes" rc_is default-green 0
check "default: the oneshot service is skipped for its timer" says default-green "app-backup.timer active, enabled"

run_case default-inactive "$ROOT" 'app-queue.service inactive enabled
app-game-online.service active enabled TZ=Asia/Tashkent
app-backup.timer active enabled'
check "default: an inactive unit fails" rc_is default-inactive 1

run_case default-unenabled "$ROOT" 'app-queue.service active disabled
app-game-online.service active enabled TZ=Asia/Tashkent
app-backup.timer active enabled'
check "default: active but not enabled fails" rc_is default-unenabled 1
check "default: and says it dies at the next reboot" says default-unenabled "will not come back after a reboot"

run_case default-no-tz "$ROOT" 'app-queue.service active enabled
app-game-online.service active enabled TZ=UTC
app-backup.timer active enabled'
check "default: a Node unit without TZ=Asia/Tashkent fails" rc_is default-no-tz 1

run_case site-prod "$ROOT" "$ALL_GREEN" --site=prod
check "--site: the configured set passes" rc_is site-prod 0
check "--site: a configured oneshot is checked through its timer" says site-prod "app-backup.timer active, enabled"
check "--site: and the oneshot service itself is never asked about" denies site-prod "app-backup.service active"
check "--site: a site that runs every committed unit reports none skipped" denies site-prod "committed unit(s) skipped"
check "--site: neither half of a oneshot pair is counted as unrun" denies site-prod "skip  app-backup"

run_case site-prod-timer-down "$ROOT" 'app-queue.service active enabled
app-game-online.service active enabled TZ=Asia/Tashkent
app-backup.timer inactive enabled' --site=prod
check "--site: an inactive timer behind a configured oneshot fails" rc_is site-prod-timer-down 1
check "--site: and names the timer, not the service" says site-prod-timer-down "app-backup.timer is inactive"

NO_TIMER="$(build_root no-timer)"
rm "$NO_TIMER/deploy/systemd/app-backup.timer"
run_case site-oneshot-no-timer "$NO_TIMER" "$ALL_GREEN" --site=prod
check "--site: a configured oneshot with no committed timer fails" rc_is site-oneshot-no-timer 1
check "--site: and says the timer is missing" says site-oneshot-no-timer "no committed timer beside it"

STAGING_GREEN='lara-app-queue.service active enabled
lara-app-game-online.service active enabled TZ=Asia/Tashkent'

run_case site-staging "$ROOT" "$STAGING_GREEN" --site=staging
check "--site: prefixed names are checked, not the committed basenames" rc_is site-staging 0
check "--site: the prefixed unit is the one asked about" says site-staging "lara-app-queue.service active, enabled"
check "--site: a committed unit the site does not run is skipped" says site-staging "skip  app-backup.service"
check "--site: its timer is skipped too, not silently dropped" says site-staging "skip  app-backup.timer"
check "--site: a unit the site does run is never reported skipped" denies site-staging "skip  app-queue.service"
check "--site: the skip note counts them" says site-staging "2 committed unit(s) skipped"

# F-11: the TZ assertion must survive the prefix, or a staging run passes with it never asked.
run_case site-staging-no-tz "$ROOT" 'lara-app-queue.service active enabled
lara-app-game-online.service active enabled TZ=UTC' --site=staging
check "--site: the TZ assertion still fires under a prefix" rc_is site-staging-no-tz 1
check "--site: and names the prefixed unit" says site-staging-no-tz "lara-app-game-online.service has no TZ=Asia/Tashkent"

OPEN_UNITS="app-queue.service"
run_case default-open "$ROOT" "$ALL_GREEN"
check "default: a unit that runs without the hardening lines fails" rc_is default-open 1
check "default: and names each missing line" says default-open "app-queue.service is set to run without NoNewPrivileges PrivateTmp ProtectSystem"
check "default: a unit that has them is reported" says default-open "app-game-online.service is set to run hardened"

OPEN_UNITS="app-backup.service"
run_case default-open-oneshot "$ROOT" "$ALL_GREEN"
check "default: the service behind a timer is asked too" rc_is default-open-oneshot 1
run_case site-open-oneshot "$ROOT" "$ALL_GREEN" --site=prod
check "--site: the service behind a timer is asked too" rc_is site-open-oneshot 1
check "--site: and is named" says site-open-oneshot "app-backup.service is set to run without NoNewPrivileges"

OPEN_UNITS="lara-app-queue.service"
run_case site-open-prefixed "$ROOT" "$STAGING_GREEN" --site=staging
check "--site: a prefixed unit without the lines fails" rc_is site-open-prefixed 1
check "--site: under its own name" says site-open-prefixed "lara-app-queue.service is set to run without NoNewPrivileges"
OPEN_UNITS=""

PROTECT=strict run_case default-strict "$ROOT" "$ALL_GREEN"
check "default: a stricter file system setting passes" rc_is default-strict 0
PROTECT=yes run_case default-yes "$ROOT" "$ALL_GREEN"
check "default: a weaker file system setting fails" rc_is default-yes 1
check "default: and only that line is named" says default-yes "app-queue.service is set to run without ProtectSystem"

for unit in "$REPO"/deploy/systemd/*.service; do
    check "committed $(basename "$unit"): NoNewPrivileges" grep -qx 'NoNewPrivileges=true' "$unit"
    check "committed $(basename "$unit"): PrivateTmp" grep -qx 'PrivateTmp=true' "$unit"
    check "committed $(basename "$unit"): ProtectSystem" grep -qxE 'ProtectSystem=(full|strict)' "$unit"
done

NAMED_ONLY="$(build_root named-only)"
cat > "$NAMED_ONLY/deploy/release/prod.conf" <<'CONF'
UNITS="app-queue.service app-ai-generation-1.service"
ONESHOT_UNITS=""
CONF
run_case site-uncommitted "$NAMED_ONLY" 'app-queue.service active enabled' --site=prod
check "--site: a configured name with no committed file fails" rc_is site-uncommitted 1
check "--site: and names the install-before-naming order" says site-uncommitted "install it before the config names it"

run_case bad-arg "$ROOT" "$ALL_GREEN" --nope
check "an unknown argument cannot run: exit 2" rc_is bad-arg 2

run_case missing-site "$ROOT" "$ALL_GREEN" --site=nowhere
check "a site with no release config cannot run: exit 2" rc_is missing-site 2

EMPTY="$(build_root empty-site)"
cat > "$EMPTY/deploy/release/prod.conf" <<'CONF'
UNITS=""
ONESHOT_UNITS=""
CONF
run_case site-empty "$EMPTY" "$ALL_GREEN" --site=prod
check "a site that runs nothing cannot pass: exit 2" rc_is site-empty 2
check "and says nothing was checked" says site-empty "no units to check for prod"

run_case help "$ROOT" "$ALL_GREEN" --help
check "--help exits 0" rc_is help 0
check "--help prints the usage line" says help "usage:"

if [ "$fail" -eq 0 ]; then
    echo "verify-units.sh: all cases pass"
else
    echo "verify-units.sh: cases failed"
fi
exit "$fail"
