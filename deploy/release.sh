#!/usr/bin/env bash
set -euo pipefail
export -n RELEASE_GITHUB_TOKEN

usage() {
    cat <<'USAGE'
usage: deploy/release.sh [--config=<file>] <command> [options]

commands:
  deploy --ref=<git-ref>          build <git-ref> from GIT_REMOTE into a new release and activate it
  deploy --artifact=<file.tar.gz> unpack a CI release artifact into a new release and activate it
         [--no-backup]            allow pending migrations without PRE_MIGRATE_BACKUP
         [--publish-legal=<doc[,doc]>]
                                  publish these legal document versions before the legal check
         [--legal-effective-at=<YYYY-MM-DD>]
                                  their effective date when it is not the version label
         [--no-drain]             restart changed REALTIME_UNITS without waiting for live rooms
         [--unproven=<reason>]    skip the REQUIRE_RELEASED_IN proof and log the reason
  rollback [<release-id>]         activate <release-id>, or the release before the current one
         [--no-drain]             as for deploy
  status                          print the active release and the retained ones

The config file defaults to $RELEASE_CONFIG, then /etc/edugames-release.conf.
See docs/production-operations.md, "Release directories".
USAGE
}

log() {
    printf '%s %s\n' "$(date '+%Y-%m-%d %H:%M:%S')" "$*"
}

die() {
    echo "release: $*" >&2
    exit 1
}

CONFIG="${RELEASE_CONFIG:-/etc/edugames-release.conf}"
COMMAND=""
REF=""
ARTIFACT=""
NO_BACKUP=0
NO_DRAIN=0
PUBLISH_LEGAL=""
LEGAL_EFFECTIVE_AT=""
TARGET=""
UNPROVEN=""
UNPROVEN_GIVEN=0

for arg in "$@"; do
    case "$arg" in
        --config=*) CONFIG="${arg#--config=}" ;;
        --ref=*) REF="${arg#--ref=}" ;;
        --artifact=*) ARTIFACT="${arg#--artifact=}" ;;
        --no-backup) NO_BACKUP=1 ;;
        --no-drain) NO_DRAIN=1 ;;
        --unproven=*) UNPROVEN="${arg#--unproven=}"; UNPROVEN_GIVEN=1 ;;
        --publish-legal=*) PUBLISH_LEGAL="${arg#--publish-legal=}" ;;
        --legal-effective-at=*) LEGAL_EFFECTIVE_AT="${arg#--legal-effective-at=}" ;;
        -h|--help) usage; exit 0 ;;
        deploy|rollback|status)
            [ -z "$COMMAND" ] || die "only one command is allowed"
            COMMAND="$arg"
            ;;
        -*) usage >&2; exit 2 ;;
        *)
            [ "$COMMAND" = "rollback" ] && [ -z "$TARGET" ] || { usage >&2; exit 2; }
            TARGET="$arg"
            ;;
    esac
done

[ -n "$COMMAND" ] || { usage >&2; exit 2; }
if [ -n "$PUBLISH_LEGAL" ]; then
    [ "$COMMAND" = deploy ] || die "--publish-legal applies to deploy only"
    [[ "$PUBLISH_LEGAL" =~ ^[a-z0-9_]+(,[a-z0-9_]+)*$ ]] || die "--publish-legal takes document keys separated by commas: $PUBLISH_LEGAL"
fi
if [ -n "$LEGAL_EFFECTIVE_AT" ]; then
    [ -n "$PUBLISH_LEGAL" ] || die "--legal-effective-at needs --publish-legal"
    [[ "$LEGAL_EFFECTIVE_AT" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]] || die "--legal-effective-at takes a YYYY-MM-DD date: $LEGAL_EFFECTIVE_AT"
    [ "$(date -d "$LEGAL_EFFECTIVE_AT" +%F 2>/dev/null)" = "$LEGAL_EFFECTIVE_AT" ] || die "--legal-effective-at is not a calendar date: $LEGAL_EFFECTIVE_AT"
fi
if [ "$UNPROVEN_GIVEN" = 1 ]; then
    [ "$COMMAND" = deploy ] || die "--unproven applies to deploy only"
    [[ "$UNPROVEN" =~ ^[A-Za-z0-9][A-Za-z0-9._:-]{7,79}$ ]] || die "--unproven takes a reason of 8 to 80 characters from letters, digits, . _ : - without spaces: $UNPROVEN"
fi
[ -f "$CONFIG" ] || die "config not found: $CONFIG"

CONFIG_OWNER="$(stat -c '%u' "$CONFIG")"
CONFIG_MODE="$(stat -c '%a' "$CONFIG")"
if [ "$CONFIG_OWNER" != "0" ] && [ "$CONFIG_OWNER" != "$(id -u)" ]; then
    die "$CONFIG must be owned by root or the invoking user"
fi
case "$CONFIG_MODE" in
    *[2367]?|*[2367]) die "$CONFIG is group- or world-writable (mode $CONFIG_MODE)" ;;
esac

APP_BASE=""
APP_USER="www"
APP_GROUP=""
SOURCE_OWNER="root"
PHP_BIN="php"
COMPOSER_BIN="composer"
BUILD_PATH=""
BUILD_CACHE="/var/cache/edugames-release"
NPM_REGISTRY="https://registry.npmjs.org"
GIT_REMOTE=""
FPM_RELOAD=""
UNITS=""
REALTIME_UNITS=""
REALTIME_DRAIN_SECONDS=300
REALTIME_DRAIN_INTERVAL=5
SMOKE_URLS=""
SMOKE_ATTEMPTS=5
SMOKE_DELAY=3
KEEP_RELEASES=5
PRE_MIGRATE_BACKUP=""
SHARED_LINKS=""
REALTIME_NGINX_TARGET=""
REALTIME_NGINX_TEST=""
REALTIME_NGINX_RELOAD=""
REALTIME_NGINX_VERIFY_URL=""
REALTIME_NGINX_VERIFY_HOST=""
REQUIRE_RELEASED_IN=""

. "$CONFIG"

APP_GROUP="${APP_GROUP:-$APP_USER}"

[ -n "$APP_BASE" ] || die "APP_BASE is not set in $CONFIG"
case "$APP_BASE" in
    /*) ;;
    *) die "APP_BASE must be an absolute path" ;;
esac
[ "$APP_BASE" != "/" ] || die "APP_BASE must not be /"
[[ "$KEEP_RELEASES" =~ ^[0-9]+$ ]] && [ "$KEEP_RELEASES" -ge 2 ] || die "KEEP_RELEASES must be at least 2"
[[ "$REALTIME_DRAIN_SECONDS" =~ ^[0-9]+$ ]] || die "REALTIME_DRAIN_SECONDS must be a whole number of seconds"
[[ "$REALTIME_DRAIN_INTERVAL" =~ ^[0-9]+$ ]] && [ "$REALTIME_DRAIN_INTERVAL" -ge 1 ] || die "REALTIME_DRAIN_INTERVAL must be at least 1"
if [ -n "$REALTIME_NGINX_TARGET" ]; then
    case "$REALTIME_NGINX_TARGET" in
        /*) ;;
        *) die "REALTIME_NGINX_TARGET must be an absolute path" ;;
    esac
fi
[ -z "$REALTIME_NGINX_VERIFY_HOST" ] || [ -n "$REALTIME_NGINX_VERIFY_URL" ] || die "REALTIME_NGINX_VERIFY_HOST needs REALTIME_NGINX_VERIFY_URL"

in_list() {
    case " $2 " in
        *" $1 "*) return 0 ;;
    esac
    return 1
}

REALTIME_NAMES=""
declare -A REALTIME_HEALTH=()
for entry in $REALTIME_UNITS; do
    unit="${entry%%=*}"
    url=""
    [ "$unit" = "$entry" ] || url="${entry#*=}"
    [ -n "$unit" ] || die "REALTIME_UNITS entry must be <unit> or <unit>=<health-url>: $entry"
    [ "$unit" = "$entry" ] || [ -n "$url" ] || die "REALTIME_UNITS entry has an empty health URL: $entry"
    in_list "$unit" "$UNITS" || die "REALTIME_UNITS names $unit, which is not in UNITS"
    REALTIME_NAMES="$REALTIME_NAMES $unit"
    REALTIME_HEALTH[$unit]="$url"
done

if [ "$(id -u)" != "0" ]; then
    [ "$(id -un)" = "$APP_USER" ] || die "run as root, or as APP_USER ($APP_USER)"
    [ -z "$SOURCE_OWNER" ] || die "SOURCE_OWNER needs root; leave it empty to run as $APP_USER"
fi

SCRIPT_ROOT="$(dirname "$(dirname "$(readlink -f "${BASH_SOURCE[0]}")")")"
RELEASES="$APP_BASE/releases"
SHARED="$APP_BASE/shared"
CURRENT="$APP_BASE/current"

REALTIME_INPUTS=(realtime resources/data/bad_words.json)
REALTIME_FINGERPRINT_JS="$(cat <<'JS'
const fs = require("fs");
const path = require("path");
const crypto = require("crypto");
const { builtinModules } = require("module");
const root = fs.realpathSync(process.argv[1]);
const lines = [];
const seenFiles = new Set();
const seenPackages = new Set();
const scripts = [];
const packages = [];
const digest = (file) => crypto.createHash("sha256").update(fs.readFileSync(file)).digest("hex");
const inside = (file) => file === root || file.startsWith(root + path.sep);
function walk(dir, skip, visit) {
  for (const name of fs.readdirSync(dir).sort()) {
    const full = path.join(dir, name);
    const stat = fs.lstatSync(full);
    if (stat.isDirectory()) {
      if (!skip.includes(name)) walk(full, skip, visit);
    } else if (stat.isFile()) {
      visit(full);
    } else if (stat.isSymbolicLink()) {
      lines.push("link " + path.relative(root, full) + " " + fs.readlinkSync(full));
    }
  }
}
function addFile(file) {
  if (seenFiles.has(file)) return;
  seenFiles.add(file);
  lines.push("file " + path.relative(root, file) + " " + digest(file));
  if (/\.[cm]?js$/.test(file)) scripts.push(file);
}
function resolveLocal(from, spec) {
  const base = path.resolve(path.dirname(from), spec);
  for (const candidate of [base, base + ".cjs", base + ".js", base + ".json", path.join(base, "index.js")]) {
    if (fs.existsSync(candidate) && fs.statSync(candidate).isFile()) return candidate;
  }
  return null;
}
function resolvePackage(fromDir, name) {
  for (let dir = fromDir; ; dir = path.dirname(dir)) {
    const candidate = path.join(dir, "node_modules", name);
    if (fs.existsSync(path.join(candidate, "package.json"))) return candidate;
    if (dir === root || !inside(dir)) return null;
  }
}
function addPackage(fromDir, name, by) {
  const dir = resolvePackage(fromDir, name);
  if (dir === null) {
    lines.push("missing " + by + " " + name);
  } else if (!seenPackages.has(dir)) {
    seenPackages.add(dir);
    packages.push(dir);
  }
}
for (const input of process.argv.slice(2)) {
  const full = path.join(root, input);
  if (!fs.existsSync(full)) lines.push("absent " + input);
  else if (fs.lstatSync(full).isDirectory()) walk(full, ["tests", "node_modules"], addFile);
  else addFile(full);
}
const pattern = /\brequire\(\s*(["'])([^"'\n]+)\1\s*\)/g;
while (scripts.length > 0) {
  const file = scripts.shift();
  const by = path.relative(root, file);
  for (const match of fs.readFileSync(file, "utf8").matchAll(pattern)) {
    const spec = match[2];
    if (spec.startsWith("node:") || builtinModules.includes(spec)) continue;
    if (spec.startsWith(".") || spec.startsWith("/")) {
      const target = resolveLocal(file, spec);
      if (target === null) lines.push("missing " + by + " " + spec);
      else if (!inside(target)) throw new Error(by + " requires " + spec + " outside the release");
      else addFile(target);
    } else {
      const parts = spec.split("/");
      addPackage(path.dirname(file), spec.startsWith("@") ? parts.slice(0, 2).join("/") : parts[0], by);
    }
  }
}
while (packages.length > 0) {
  const dir = packages.shift();
  walk(dir, ["node_modules"], (file) => lines.push("file " + path.relative(root, file) + " " + digest(file)));
  const manifest = JSON.parse(fs.readFileSync(path.join(dir, "package.json"), "utf8"));
  const deps = Object.assign({}, manifest.peerDependencies, manifest.optionalDependencies, manifest.dependencies);
  for (const name of Object.keys(deps).sort()) addPackage(dir, name, path.relative(root, dir));
}
lines.sort();
process.stdout.write(crypto.createHash("sha256").update(lines.join("\n")).digest("hex") + "\n");
JS
)"

as_app() {
    if [ "$(id -un)" = "$APP_USER" ]; then
        env "$@"
    else
        runuser -u "$APP_USER" -- env "$@"
    fi
}

build_env() {
    local path="$PATH"
    [ -z "$BUILD_PATH" ] || path="$BUILD_PATH:$PATH"
    printf '%s\n' \
        "HOME=$BUILD_CACHE/home" \
        "PATH=$path" \
        "COMPOSER_HOME=$BUILD_CACHE/composer" \
        "npm_config_cache=$BUILD_CACHE/npm" \
        "npm_config_registry=$NPM_REGISTRY" \
        "npm_config_update_notifier=false" \
        "npm_config_fund=false" \
        "npm_config_audit=false"
}

SCRATCH=""
make_scratch() {
    [ -n "$SCRATCH" ] || SCRATCH="$(mktemp -d "$APP_BASE/.work.XXXXXX")"
}

trusted_file() {
    [ -f "$1" ] && [ ! -L "$1" ] || return 1
    local owner mode
    owner="$(stat -c '%u' "$1")"
    mode="$(stat -c '%a' "$1")"
    [ "$owner" = "0" ] || [ "$owner" = "$(id -u)" ] || return 1
    case "$mode" in
        *[2367]?|*[2367]) return 1 ;;
    esac
    return 0
}

in_release() {
    local dir="$1"
    shift
    local -a envs
    mapfile -t envs < <(build_env)
    (cd "$dir" && as_app "${envs[@]}" "$@")
}

artisan() {
    local dir="$1"
    shift
    in_release "$dir" "$PHP_BIN" artisan "$@" --no-interaction
}

current_id() {
    [ -L "$CURRENT" ] || return 0
    basename "$(readlink "$CURRENT")"
}

release_ids() {
    [ -d "$RELEASES" ] || return 0
    find "$RELEASES" -mindepth 1 -maxdepth 1 -type d ! -name '*.partial' -printf '%f\n' | sort
}

unfit_release() {
    [ -f "$APP_BASE/release.log" ] || return 1
    awk -v id="$1" '
        $2 == id { bad = ($3 == "deploy-failed" || (index($3, "rollback-from:") == 1 && NF > 3)) }
        $3 == "rollback-from:" id && ($2 "") < (id "") { bad = 1 }
        END { exit !bad }
    ' "$APP_BASE/release.log"
}

previous_id() {
    local active="$1" prev="" id
    while IFS= read -r id; do
        [ "$id" = "$active" ] && break
        unfit_release "$id" || prev="$id"
    done < <(release_ids)
    printf '%s' "$prev"
}

activate() {
    local id="$1"
    [ -d "$RELEASES/$id" ] || die "no such release: $id"
    ln -sfn "releases/$id" "$APP_BASE/.current.next"
    mv -Tf "$APP_BASE/.current.next" "$CURRENT"
    log "current -> releases/$id"
}

reload_runtime() {
    local rc=0 unit
    if [ -n "$FPM_RELOAD" ]; then
        log "reloading PHP-FPM"
        bash -c "$FPM_RELOAD" || { log "reload FAILED: PHP-FPM"; rc=1; }
    fi
    artisan "$CURRENT/" queue:restart >/dev/null || { log "reload FAILED: queue:restart"; rc=1; }
    artisan "$CURRENT/" schedule:clear-cache >/dev/null || { log "reload FAILED: schedule:clear-cache"; rc=1; }
    for unit in $UNITS; do
        if in_list "$unit" "$REALTIME_NAMES" && ! in_list "$unit" "$RESTART_REALTIME"; then
            continue
        fi
        log "restarting $unit"
        if systemctl restart "$unit"; then
            ! in_list "$unit" "$REALTIME_NAMES" || record_realtime "$unit" record
        else
            log "reload FAILED: $unit"
            rc=1
            ! in_list "$unit" "$REALTIME_NAMES" || record_realtime "$unit" forget
        fi
    done
    return "$rc"
}

RESTART_REALTIME=""
REALTIME_STATE="$APP_BASE/.realtime-units"

main_pid() {
    local pid
    pid="$(systemctl show -p MainPID --value "$1" 2>/dev/null || true)"
    [[ "$pid" =~ ^[1-9][0-9]*$ ]] || return 0
    printf '%s' "$pid"
}

running_release() {
    local pid cwd releases
    pid="$(main_pid "$1")"
    [ -n "$pid" ] || return 0
    cwd="$(readlink "/proc/$pid/cwd" 2>/dev/null || true)"
    releases="$(cd -P "$RELEASES" 2>/dev/null && pwd)" || return 0
    case "$cwd" in
        "$releases"/*) ;;
        *) return 0 ;;
    esac
    cwd="${cwd#"$releases"/}"
    cwd="${cwd%%/*}"
    [[ "$cwd" =~ ^[0-9]{8}-[0-9]{6}-[0-9a-f]{7}$ ]] || return 0
    printf '%s' "$cwd"
}

exec_target() {
    local path
    path="$(systemctl show -p ExecStart --value "$1" 2>/dev/null | sed -nE 's/^[{ ]*path=([^ ;]+).*/\1/p' | head -n 1)"
    [ -n "$path" ] || return 1
    readlink -f -- "$path"
}

unit_digest() {
    local out
    out="$(systemctl cat -- "$1" 2>/dev/null)" || return 1
    [ -n "$out" ] || return 1
    printf '%s' "$out" | sha256sum | cut -d' ' -f1
}

env_digest() {
    local out
    out="$(as_app sha256sum -- "$SHARED/.env" 2>/dev/null)" || return 1
    out="${out%% *}"
    [[ "$out" =~ ^[0-9a-f]{64}$ ]] || return 1
    printf '%s' "$out"
}

recorded_realtime() {
    trusted_file "$REALTIME_STATE" || return 0
    awk -v unit="$1" '$1 == unit { print $2, $3, $4, $5 }' "$REALTIME_STATE"
}

record_realtime() {
    local unit="$1" mode="$2" pid release env definition tmp
    pid="$(main_pid "$unit")"
    release="$(current_id)"
    env="$(env_digest)" || env=""
    definition="$(unit_digest "$unit")" || definition=""
    if [ "$mode" = record ] && [ "$(systemctl show -p NeedDaemonReload --value "$unit" 2>/dev/null || true)" = yes ]; then
        log "WARNING realtime: $unit was restarted on its loaded definition, not the edited file on disk; run systemctl daemon-reload, and the next deploy restarts it"
        definition="pending-daemon-reload"
    fi
    if [ "$mode" = record ] && { [ -z "$pid" ] || [ -z "$release" ] || [ -z "$env" ] || [ -z "$definition" ]; }; then
        log "WARNING realtime: $unit has no MainPID, release, readable shared/.env or unit definition to record; the next deploy restarts it"
        mode=forget
    fi
    if ! tmp="$(mktemp "$REALTIME_STATE.XXXXXX" 2>/dev/null)"; then
        log "WARNING realtime: cannot create a temporary file beside $REALTIME_STATE; $unit is not recorded and the next deploy restarts it"
        return 0
    fi
    if ! {
        (
            if trusted_file "$REALTIME_STATE"; then
                awk -v unit="$unit" '$1 != unit' "$REALTIME_STATE"
            fi
            if [ "$mode" = record ]; then
                printf '%s %s %s %s %s\n' "$unit" "$pid" "$release" "$env" "$definition"
            fi
        ) > "$tmp" && chmod 0644 "$tmp" && mv -fT "$tmp" "$REALTIME_STATE"
    }; then
        rm -f -- "$tmp"
        log "WARNING realtime: cannot write $REALTIME_STATE; $unit is not recorded and the next deploy restarts it"
    fi
}

realtime_fingerprint() {
    local path="$PATH"
    [ -z "$BUILD_PATH" ] || path="$BUILD_PATH:$PATH"
    [ -d "$RELEASES/$1" ] || return 1
    (cd "$RELEASES/$1" && as_app "PATH=$path" node -e "$REALTIME_FINGERPRINT_JS" "$RELEASES/$1" "${REALTIME_INPUTS[@]}" 2>/dev/null)
}

plan_realtime() {
    local target="$1" unit pid running new old reason env exe binary definition rec_pid rec_release rec_env rec_definition
    RESTART_REALTIME=""
    [ -n "$REALTIME_NAMES" ] || return 0
    new="$(realtime_fingerprint "$target")" || new=""
    env="$(env_digest)" || env=""
    for unit in $REALTIME_NAMES; do
        pid="$(main_pid "$unit")"
        running="$(running_release "$unit")"
        read -r rec_pid rec_release rec_env rec_definition <<< "$(recorded_realtime "$unit")" || true
        exe="$(readlink "/proc/${pid:-0}/exe" 2>/dev/null || true)"
        binary="$(exec_target "$unit")" || binary=""
        definition="$(unit_digest "$unit")" || definition=""
        if [ "$(systemctl show -p NeedDaemonReload --value "$unit" 2>/dev/null || true)" = yes ]; then
            log "WARNING realtime: $unit has NeedDaemonReload=yes; a restart keeps the loaded definition until systemctl daemon-reload"
        fi
        if [ "$(systemctl is-active "$unit" 2>/dev/null || true)" != "active" ] || [ -z "$pid" ]; then
            reason="it is not active"
        elif [ -z "$rec_pid" ]; then
            reason="it has no restart record in $REALTIME_STATE"
        elif [ "$rec_pid" != "$pid" ]; then
            reason="MainPID $pid is not the recorded $rec_pid"
        elif [ -z "$running" ] || [ "$running" != "$rec_release" ]; then
            reason="its working directory is not the recorded releases/$rec_release"
        elif [ -z "$exe" ] || [[ "$exe" == *" (deleted)" ]]; then
            reason="its executable was replaced or is unreadable"
        elif [ -z "$binary" ] || [ "$binary" != "$exe" ]; then
            reason="its ExecStart binary resolves to ${binary:-nothing}, not the running $exe"
        elif [ -z "$definition" ] || [ "$definition" != "$rec_definition" ]; then
            reason="its unit definition changed since it started"
        elif [ -z "$env" ] || [ "$env" != "$rec_env" ]; then
            reason="shared/.env changed since it started"
        elif [ -z "$new" ] || ! old="$(realtime_fingerprint "$running")" || [ -z "$old" ]; then
            reason="no realtime fingerprint for releases/$running or releases/$target"
        elif [ "$old" != "$new" ]; then
            reason="realtime code changed from releases/$running"
        else
            log "realtime: $unit skipped, realtime code and shared/.env unchanged (runs from releases/$running)"
            continue
        fi
        log "realtime: $unit will restart, $reason"
        RESTART_REALTIME="$RESTART_REALTIME $unit"
    done
}

live_rooms() {
    local body rooms
    body="$(curl -fsS --max-time 5 "$1" 2>/dev/null)" || return 1
    rooms="$(printf '%s' "$body" | sed -nE 's/.*"rooms"[[:space:]]*:[[:space:]]*([0-9]+).*/\1/p')"
    [ -n "$rooms" ] || return 1
    printf '%s' "$rooms"
}

drain_realtime() {
    local unit rooms watch="" next busy last="" start="$SECONDS"
    [ -n "$RESTART_REALTIME" ] || return 0
    if [ "$NO_DRAIN" = 1 ]; then
        log "realtime: drain skipped (--no-drain)"
        return 0
    fi
    for unit in $RESTART_REALTIME; do
        if [ -n "${REALTIME_HEALTH[$unit]}" ]; then
            watch="$watch $unit"
        else
            log "realtime: $unit has no health URL; restarting it without a drain"
        fi
    done
    while [ -n "$watch" ]; do
        busy=""
        next=""
        for unit in $watch; do
            if ! rooms="$(live_rooms "${REALTIME_HEALTH[$unit]}")"; then
                log "realtime: $unit reports no room count; restarting it without a drain"
                continue
            fi
            next="$next $unit"
            [ "$rooms" = 0 ] || busy="$busy $unit=$rooms"
        done
        watch="$next"
        [ -n "$watch" ] || return 0
        if [ -z "$busy" ]; then
            log "realtime: drained, no live rooms after $((SECONDS - start))s"
            return 0
        fi
        if [ $((SECONDS - start)) -ge "$REALTIME_DRAIN_SECONDS" ]; then
            log "realtime: drain timed out after $((SECONDS - start))s; the restart drops live rooms:$busy"
            return 0
        fi
        if [ -z "$last" ] && [ "$COMMAND" = deploy ]; then
            log "realtime: interrupting the drain discards the unactivated release; nothing is migrated or activated yet"
        fi
        [ "$busy" = "$last" ] || log "realtime: waiting up to ${REALTIME_DRAIN_SECONDS}s for live rooms:$busy"
        last="$busy"
        sleep "$REALTIME_DRAIN_INTERVAL"
    done
}

# The Reverb app key lives in shared/.env, never in the repository, so the nginx
# location that proxies the handshake is rendered per host. The renderer writes
# only when the bytes differ, so a deploy that changes neither the key nor a
# port reloads nothing.
#
# `$2` is `required` on the way forward and `optional` on the way back. The
# installed snippet does not depend on the release at all — it depends on
# shared/.env and the template — so a missing installer must never be a reason to
# abandon a rollback half-way, with `current` already moved and nothing reloaded.
#
# Nothing under releases/ runs as root: a deploy takes these files from the
# commit in repo.git, a rollback takes the ones beside this script.
REALTIME_NGINX_FILES=(scripts/install-realtime-nginx.sh scripts/verify-realtime-guard.sh deploy/nginx/realtime.conf.template)
REALTIME_TOOLS=""

take_realtime_tools() {
    local sha="$1" repo="$APP_BASE/repo.git" commit
    local -a files
    [ -n "$REALTIME_NGINX_TARGET" ] || return 0
    if ! commit="$(git --git-dir="$repo" rev-parse --verify --quiet "$sha^{commit}" 2>/dev/null)"; then
        log "commit $sha is not in $repo; fetching it from GIT_REMOTE"
        update_mirror || die "cannot fetch GIT_REMOTE into $repo, and the realtime nginx installer is taken from there; nothing was deployed"
        commit="$(git --git-dir="$repo" rev-parse --verify --quiet "$sha^{commit}" 2>/dev/null)" ||
            die "commit $sha is not in $repo even after a fetch from GIT_REMOTE, and the realtime nginx installer is taken from there, never from the release; nothing was deployed"
    fi
    make_scratch
    REALTIME_TOOLS="$SCRATCH/tools"
    mkdir "$REALTIME_TOOLS"
    mapfile -t files < <(git --git-dir="$repo" ls-tree -r --name-only "$commit" -- "${REALTIME_NGINX_FILES[@]}")
    [ "${#files[@]}" -gt 0 ] || return 0
    git --git-dir="$repo" archive --format=tar "$commit" -- "${files[@]}" | tar -x --no-same-owner -C "$REALTIME_TOOLS"
}

own_realtime_tools() {
    local file
    case "$SCRIPT_ROOT/" in
        "$(readlink -f "$RELEASES")"/*) return 1 ;;
    esac
    for file in "${REALTIME_NGINX_FILES[@]}"; do
        trusted_file "$SCRIPT_ROOT/$file" || return 1
    done
}

install_realtime_nginx() {
    local dir="$1" mode="${2:-required}" tools="$REALTIME_TOOLS" installer args=()

    if [ -z "$REALTIME_NGINX_TARGET" ]; then
        log "REALTIME_NGINX_TARGET is not set in $CONFIG: the realtime nginx guard is NOT rendered on this host, so rotating REVERB_APP_KEY would leave it matching the old key"
        return 0
    fi

    if [ "$mode" = "required" ] && [ ! -f "$tools/scripts/install-realtime-nginx.sh" ]; then
        log "no scripts/install-realtime-nginx.sh in this release; realtime nginx guard left as installed"
        return 1
    fi
    if [ "$mode" = "optional" ] || ! grep -qF -- '--read-as=' "$tools/scripts/install-realtime-nginx.sh"; then
        [ "$mode" = "optional" ] || log "this release's realtime nginx installer predates --read-as; using the one beside this script"
        tools="$SCRIPT_ROOT"
        if ! own_realtime_tools; then
            log "no usable realtime nginx installer beside this script: ${REALTIME_NGINX_FILES[*]} must be in $SCRIPT_ROOT, outside $RELEASES, owned by root or the invoking user and writable by no one else; realtime nginx guard left as installed"
            [ "$mode" = "optional" ] && return 0
            return 1
        fi
    fi
    installer="$tools/scripts/install-realtime-nginx.sh"
    if [ ! -f "$SHARED/.env" ]; then
        log "no $SHARED/.env; realtime nginx guard NOT rendered"
        [ "$mode" = "optional" ] && return 0
        return 1
    fi

    args=("--env=$SHARED/.env" "--target=$REALTIME_NGINX_TARGET" "--php=$PHP_BIN" "--app-root=$dir" "--read-as=$APP_USER")
    [ -z "$REALTIME_NGINX_TEST" ] || args+=("--test=$REALTIME_NGINX_TEST")
    [ -z "$REALTIME_NGINX_RELOAD" ] || args+=("--reload=$REALTIME_NGINX_RELOAD")
    [ -z "$REALTIME_NGINX_VERIFY_URL" ] || args+=("--verify=$REALTIME_NGINX_VERIFY_URL")
    [ -z "$REALTIME_NGINX_VERIFY_HOST" ] || args+=("--verify-host=$REALTIME_NGINX_VERIFY_HOST")

    bash "$installer" "${args[@]}"
}

smoke() {
    local url unit attempt ok
    for url in $SMOKE_URLS; do
        ok=0
        for attempt in $(seq 1 "$SMOKE_ATTEMPTS"); do
            if curl -fsS -o /dev/null --max-time 15 "$url"; then
                ok=1
                break
            fi
            [ "$attempt" = "$SMOKE_ATTEMPTS" ] || sleep "$SMOKE_DELAY"
        done
        [ "$ok" = 1 ] || { log "smoke FAILED: $url"; return 1; }
        log "smoke ok: $url"
    done
    for unit in $UNITS; do
        if [ "$(systemctl is-active "$unit" 2>/dev/null || true)" != "active" ]; then
            log "smoke FAILED: $unit is not active"
            return 1
        fi
    done
    return 0
}

prune() {
    local active="$1" prev="$2" pinned="" unit id
    local -a ids unfit=() fit=()
    mapfile -t ids < <(release_ids)
    local excess=$(( ${#ids[@]} - KEEP_RELEASES ))
    for id in "${ids[@]}"; do
        if unfit_release "$id"; then unfit+=("$id"); else fit+=("$id"); fi
    done
    for unit in $REALTIME_NAMES; do
        pinned="$pinned $(running_release "$unit")"
    done
    for id in "${unfit[@]}" "${fit[@]}"; do
        [ "$excess" -gt 0 ] || break
        if [ "$id" = "$active" ] || [ "$id" = "$prev" ]; then
            continue
        fi
        if in_list "$id" "$pinned"; then
            log "keeping releases/$id, a realtime unit still runs from it"
            continue
        fi
        [[ "$id" =~ ^[0-9]{8}-[0-9]{6}-[0-9a-f]{7}$ ]] || continue
        log "pruning releases/$id"
        rm -rf -- "${RELEASES:?}/$id"
        excess=$((excess - 1))
    done
}

record() {
    local file="$APP_BASE/release.log"
    if [ ! -e "$file" ]; then
        : > "$file"
        chmod 0644 "$file"
    fi
    printf '%s %s %s\n' "$(date '+%Y-%m-%dT%H:%M:%S%z')" "$1" "$2" >> "$file"
}

link_shared() {
    local dir="$1"
    [ -f "$SHARED/.env" ] || die "missing $SHARED/.env"
    [ -d "$SHARED/storage" ] || die "missing $SHARED/storage"
    rm -rf -- "${dir:?}/storage" "$dir/.env" "$dir/public/storage"
    ln -s ../../shared/.env "$dir/.env"
    ln -s ../../shared/storage "$dir/storage"
    ln -s ../storage/app/public "$dir/public/storage"
    mkdir -p "$dir/bootstrap/cache"
    local entry path target
    for entry in $SHARED_LINKS; do
        path="${entry%%=*}"
        target="${entry#*=}"
        [ -n "$path" ] && [ "$path" != "$entry" ] && [ -n "$target" ] || die "SHARED_LINKS entry must be <release-path>=<target>: $entry"
        case "$path" in
            /*|*..*) die "SHARED_LINKS path must be relative to the release: $path" ;;
        esac
        case "$target" in
            /*) ;;
            *) target="$SHARED/$target" ;;
        esac
        [ -e "$target" ] || die "SHARED_LINKS target does not exist: $target"
        mkdir -p "$(dirname "$dir/$path")"
        rm -rf -- "${dir:?}/$path"
        ln -s "$target" "$dir/$path"
    done
}

update_mirror() {
    [ -n "$GIT_REMOTE" ] || die "GIT_REMOTE is not set in $CONFIG"
    local repo="$APP_BASE/repo.git"
    if [ ! -d "$repo" ]; then
        git clone --quiet --mirror "$GIT_REMOTE" "$repo"
    else
        git --git-dir="$repo" remote set-url origin "$GIT_REMOTE" &&
            git --git-dir="$repo" fetch --quiet --prune origin
    fi
}

resolve_ref() {
    local repo="$APP_BASE/repo.git"
    update_mirror
    git --git-dir="$repo" rev-parse --verify --quiet "$REF^{commit}" || die "unknown ref: $REF"
}

needs_build() {
    [ ! -f "$1/vendor/autoload.php" ] || [ ! -f "$1/public/build/manifest.json" ]
}

build() {
    local dir="$1"
    if [ ! -f "$dir/vendor/autoload.php" ]; then
        log "composer install"
        in_release "$dir" "$COMPOSER_BIN" install --no-dev --prefer-dist --optimize-autoloader --no-interaction --no-progress
    fi
    if [ ! -f "$dir/public/build/manifest.json" ]; then
        log "npm ci + build"
        in_release "$dir" npm ci --no-progress
        in_release "$dir" npm run build
        in_release "$dir" npm prune --omit=dev --no-progress
    fi
    [ -f "$dir/public/build/manifest.json" ] || die "build produced no public/build/manifest.json"
}

write_marker() {
    local dir="$1"
    shift
    make_scratch
    printf 'id=%s\nsha=%s\nsource=%s\nbuilt=%s\n' "$@" > "$SCRATCH/marker"
    chmod 0644 "$SCRATCH/marker"
    rm -rf -- "${dir:?}/.release"
    mv -fT -- "$SCRATCH/marker" "$dir/.release"
}

secure_source() {
    local dir="$1"
    if [ -n "$SOURCE_OWNER" ]; then
        chown -R "$SOURCE_OWNER:$APP_GROUP" "$dir"
        chmod -R go-w "$dir"
    fi
    [ "$(id -u)" = "0" ] || return 0
    [ -d "$dir/bootstrap/cache" ] && [ ! -L "$dir/bootstrap" ] && [ ! -L "$dir/bootstrap/cache" ] ||
        die "bootstrap/cache in $dir is not a directory of the release; it was not activated"
    chown -R "$APP_USER:$APP_GROUP" "$dir/bootstrap/cache"
}

warm_caches() {
    local dir="$1"
    log "caching config, routes, views, events, filament"
    artisan "$dir" config:cache >/dev/null
    artisan "$dir" route:cache >/dev/null
    artisan "$dir" view:cache >/dev/null
    artisan "$dir" event:cache >/dev/null
    artisan "$dir" filament:optimize >/dev/null
    in_release "$dir" find bootstrap/cache -maxdepth 1 -type f -name '*.php' -exec chmod 640 {} +
}

migrate() {
    local dir="$1"
    if artisan "$dir" migrate:status --pending=1 >/dev/null 2>&1; then
        log "no pending migrations"
        return 0
    fi
    artisan "$dir" migrate:status >/dev/null || die "migrate:status failed; the database is unreachable or misconfigured"
    if [ -n "$PRE_MIGRATE_BACKUP" ]; then
        log "pending migrations: running PRE_MIGRATE_BACKUP"
        bash -c "$PRE_MIGRATE_BACKUP" || die "PRE_MIGRATE_BACKUP failed; nothing was migrated"
    elif [ "$NO_BACKUP" != 1 ]; then
        die "pending migrations and no PRE_MIGRATE_BACKUP; set it or pass --no-backup"
    fi
    log "migrate --force"
    artisan "$dir" migrate --force
}

log_lines() {
    local line
    while IFS= read -r line; do
        [ -z "$line" ] || log "$1$line"
    done
}

legal_documents() {
    in_release "$1" "$PHP_BIN" -r 'require "vendor/autoload.php"; $app = require "bootstrap/app.php"; $app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap(); foreach (App\Support\LegalDocuments::versions() as $document => $version) { echo $document, "=", $version, " "; } echo PHP_EOL;'
}

publish_legal() {
    local dir="$1" id="$2" doc out unpublished known pair label
    if [ -n "$PUBLISH_LEGAL" ]; then
        local errors
        errors="$(mktemp)"
        if ! known="$(legal_documents "$dir" 2>"$errors")"; then
            log_lines "legal: " < "$errors"
            rm -f -- "$errors"
            die "cannot read the configured legal documents from releases/$id; nothing was published"
        fi
        rm -f -- "$errors"
        local keys=""
        for pair in $known; do
            keys="$keys ${pair%%=*}"
        done
        keys="${keys# }"
        for doc in ${PUBLISH_LEGAL//,/ }; do
            in_list "$doc" "$keys" || die "--publish-legal names $doc, which config/legal.php does not configure ($keys); nothing was published"
            [ -n "$LEGAL_EFFECTIVE_AT" ] || continue
            label=""
            for pair in $known; do
                [ "${pair%%=*}" != "$doc" ] || label="${pair#*=}"
            done
            if [[ "$label" =~ ^[0-9]{4}-[0-9]{2}-[0-9]{2}$ ]] && [[ "$LEGAL_EFFECTIVE_AT" < "$label" ]]; then
                die "--legal-effective-at=$LEGAL_EFFECTIVE_AT is earlier than $doc version $label; nothing was published"
            fi
        done
    fi
    local -a effective=()
    [ -z "$LEGAL_EFFECTIVE_AT" ] || effective=("--effective-at=$LEGAL_EFFECTIVE_AT")
    local pending=""
    if [ -n "$PUBLISH_LEGAL" ]; then
        out="$(artisan "$dir" legal:publish-version --check 2>&1)" || true
        pending="$(printf '%s\n' "$out" | sed -nE 's/^([a-z0-9_-]+) [^ ]+: would publish .*/\1/p' | paste -sd' ' -)"
    fi
    for doc in ${PUBLISH_LEGAL//,/ }; do
        if ! in_list "$doc" "$pending"; then
            log "legal: $doc is already published or cannot be published as it stands; not publishing it again"
            continue
        fi
        log "legal: publishing $doc${LEGAL_EFFECTIVE_AT:+ effective $LEGAL_EFFECTIVE_AT}"
        if ! out="$(artisan "$dir" legal:publish-version "$doc" --apply "${effective[@]}" 2>&1)"; then
            printf '%s\n' "$out" | log_lines "legal: "
            die "legal:publish-version $doc --apply failed; releases/$id was not activated and is discarded, but applied migrations stay applied"
        fi
        printf '%s\n' "$out" | log_lines "legal: "
    done
    if out="$(artisan "$dir" legal:publish-version --check 2>&1)"; then
        log "legal: every configured document version is published"
        return 0
    fi
    printf '%s\n' "$out" | log_lines "legal: "
    unpublished="$(printf '%s\n' "$out" | sed -nE 's/^([a-z0-9_-]+) [^ ]+: would publish .*/\1/p' | paste -sd, -)"
    if [ -n "$unpublished" ]; then
        for doc in ${unpublished//,/ }; do
            log "legal: $doc is not published; publish it with: php artisan legal:publish-version $doc --apply (in releases/$id), or redeploy with --publish-legal=$unpublished"
        done
    fi
    die "legal:publish-version --check failed; releases/$id was not activated and is discarded, but applied migrations stay applied"
}

DISCARD=""
ARTIFACT_COPY=""
discard_unactivated() {
    [ -z "$DISCARD" ] || rm -rf -- "$DISCARD"
    [ -z "$ARTIFACT_COPY" ] || rm -rf -- "$ARTIFACT_COPY"
    [ -z "$SCRATCH" ] || rm -rf -- "$SCRATCH"
}
trap discard_unactivated EXIT

github_auth() {
    local token="${RELEASE_GITHUB_TOKEN:-}"
    [ -n "$token" ] || return 0
    token="${token//\\/\\\\}"
    printf 'header = "Authorization: Bearer %s"\n' "${token//\"/\\\"}"
}

require_successful_ci() {
    local sha="$1" body verdict
    local -a args=(-fsS --max-time 20 --config -
        -H "Accept: application/vnd.github+json"
        -H "X-GitHub-Api-Version: 2022-11-28")
    body="$(github_auth | curl "${args[@]}" "https://api.github.com/repos/zedapi/edugames/commits/${sha}/check-runs?per_page=100")" || die "cannot read CI check-runs for $sha; nothing was deployed"
    verdict="$(printf '%s' "$body" | python3 -c '
import json, sys
required = ("deploy-artefacts", "checks", "browser", "tests")
def fail(message):
    print(message)
    sys.exit(1)
try:
    data = json.load(sys.stdin)
except json.JSONDecodeError:
    fail("CI response is not JSON")
runs = data.get("check_runs")
if not isinstance(runs, list):
    fail("CI response has no check_runs")
total = data.get("total_count")
if not isinstance(total, int) or total != len(runs):
    fail("CI check-runs page is incomplete")
def suite(run):
    try:
        return int(run["check_suite"]["id"])
    except (KeyError, TypeError, ValueError):
        fail("CI check-run has no numeric check suite id")
# A pull request run tests a merge with a base nobody proved, and its checks land on
# the head commit. Its scope job carries a mark, and one workflow run is one suite.
pull_requests = {suite(run) for run in runs if "scope (" in str(run.get("name"))}
best = {}
for run in runs:
    name = run.get("name")
    if name not in required or suite(run) in pull_requests:
        continue
    try:
        rid = int(run["id"])
    except (KeyError, TypeError, ValueError):
        fail("CI check-run id is not numeric")
    prev = best.get(name)
    if prev is None or rid > prev[0]:
        best[name] = (rid, run.get("status"), run.get("conclusion"))
if pull_requests and not best:
    fail("only a pull request run exists for this commit; CI must run on the commit itself")
missing = [name for name in required if name not in best]
if missing:
    fail("CI has no check-run for " + ", ".join(missing))
for name in required:
    _rid, status, conclusion = best[name]
    if status != "completed" or conclusion != "success":
        fail("CI " + name + " is " + str(status) + "/" + str(conclusion))
')" || die "refusing $sha: ${verdict:-unreadable CI}; nothing was deployed"
}

log_repair() {
    local file first=""
    file="$(printf '%q' "$1")"
    if [ -L "$1" ]; then
        first="cp --remove-destination \"\$(readlink -f $file)\" $file && "
    elif command -v setfacl >/dev/null 2>&1; then
        first="setfacl -b $file && "
    fi
    printf '%s' "${first}chown $(id -un):$(id -gn) $file && chmod 0644 $file"
}

require_released() {
    local digest="$1" name verdict
    case "$REQUIRE_RELEASED_IN" in
        /*) ;;
        *) die "REQUIRE_RELEASED_IN must be an absolute path; nothing was deployed" ;;
    esac
    [ -n "$ARTIFACT" ] || die "REQUIRE_RELEASED_IN is set: production takes the artifact staging ran, not --ref; nothing was deployed"
    name="$(basename "$ARTIFACT")"
    if { [ -e "$REQUIRE_RELEASED_IN" ] || [ -L "$REQUIRE_RELEASED_IN" ]; } && ! trusted_file "$REQUIRE_RELEASED_IN"; then
        die "the release log $REQUIRE_RELEASED_IN ($(stat -c '%F, %U, mode %a' "$REQUIRE_RELEASED_IN")) must be a regular file, owned by root or the invoking user and not writable by group or others; nothing was deployed. Check its lines, then run: $(log_repair "$REQUIRE_RELEASED_IN")"
    fi
    verdict="$(awk -v name="artifact:$name" -v sum="sha256:$digest" '
        $3 == "deployed" || $3 == "deploy-failed" {
            named = 0
            summed = 0
            for (i = 4; i <= NF; i++) {
                if ($i == name) named = 1
                if ($i == sum) summed = 1
            }
            if (named && summed) { ran[$2] = 1; seen = 1; bad = ($3 == "deployed" ? "" : $2) }
            next
        }
        index($3, "rollback-from:") == 1 {
            from = substr($3, length("rollback-from:") + 1)
            if ($2 in ran) bad = (NF == 3 ? "" : $2)
            else if (from in ran && ($2 "") < (from "")) bad = from
        }
        END { print (!seen ? "absent" : (bad == "" ? "released" : "unfit " bad)) }
    ' "$REQUIRE_RELEASED_IN")" || die "cannot read the release log $REQUIRE_RELEASED_IN; nothing was deployed"
    case "$verdict" in
        released) ;;
        absent) die "$REQUIRE_RELEASED_IN has no deploy of $name with sha256:$digest; nothing was deployed" ;;
        *) die "release ${verdict#unfit } of $name failed or was rolled back in $REQUIRE_RELEASED_IN; nothing was deployed" ;;
    esac
}

verify_release_commit() {
    local file="$1/RELEASE_COMMIT" sha="$2" commit=""
    if [ -f "$file" ] && ! IFS= read -r -d '' commit < "$file"; then
        commit="${commit%$'\n'}"
    else
        commit=""
    fi
    [[ "$commit" =~ ^[0-9a-f]{40}$ ]] && [[ "$commit" == "$sha"* ]] ||
        die "the artifact is named for $sha but its RELEASE_COMMIT is missing, malformed or another commit's; rebuild it with the Release workflow, or deploy a commit older than this check with --ref=<sha>, adding --unproven=<reason> where a release log is required"
}

cmd_deploy() {
    [ -n "$REF" ] || [ -n "$ARTIFACT" ] || die "deploy needs --ref=<git-ref> or --artifact=<file>"
    [ -z "$REF" ] || [ -z "$ARTIFACT" ] || die "use --ref or --artifact, not both"

    mkdir -p "$RELEASES" "$BUILD_CACHE/home" "$BUILD_CACHE/composer" "$BUILD_CACHE/npm"
    [ "$(id -u)" != "0" ] || chown -R "$APP_USER:$APP_GROUP" "$BUILD_CACHE"

    local sha source digest="" unpack=""
    if [ -n "$REF" ]; then
        sha="$(resolve_ref)"
        source="ref:$REF"
    else
        [ -f "$ARTIFACT" ] || die "artifact not found: $ARTIFACT"
        sha="$(basename "$ARTIFACT" | sed -nE 's/^release-([0-9a-f]{7,40})\.tar\.gz$/\1/p')"
        [ -n "$sha" ] || die "artifact name must be release-<sha>.tar.gz"
        # The digest must describe the bytes tar unpacks, so everything after this copy
        # reads the copy: a writer at the artifact path cannot swap it back mid-deploy.
        ARTIFACT_COPY="$(mktemp -d "$APP_BASE/.artifact.XXXXXX")"
        unpack="$ARTIFACT_COPY/release.tar.gz"
        cp -- "$ARTIFACT" "$unpack"
        digest="$(sha256sum < "$unpack" | cut -d' ' -f1)"
        source="artifact:$(basename "$ARTIFACT") sha256:$digest"
    fi

    local unproven="" swapped=""
    [ "$UNPROVEN_GIVEN" != 1 ] || unproven=" unproven:$UNPROVEN"
    if [ -z "$REQUIRE_RELEASED_IN" ]; then
        log "REQUIRE_RELEASED_IN is not set; not checking what another host released"
        [ -n "$unproven" ] || unproven=" unproven:no-release-log"
    elif [ "$UNPROVEN_GIVEN" = 1 ]; then
        log "--unproven=$UNPROVEN; not checking $REQUIRE_RELEASED_IN for what another host released"
    else
        require_released "$digest"
    fi

    require_successful_ci "$sha"
    take_realtime_tools "$sha"

    local id staging dir
    id="$(date '+%Y%m%d-%H%M%S')-${sha:0:7}"
    dir="$RELEASES/$id"
    staging="$dir.partial"
    [ ! -e "$dir" ] || die "release $id already exists"
    DISCARD="$staging"
    mkdir "$staging"
    log "building release $id ($source)"

    if [ -n "$REF" ]; then
        git --git-dir="$APP_BASE/repo.git" archive --format=tar "$sha" | tar -x --no-same-owner -C "$staging"
    else
        tar -xz --no-same-owner -f "$unpack" -C "$staging"
    fi
    [ -f "$staging/artisan" ] || die "the source has no artisan file"
    [ -z "$ARTIFACT" ] || verify_release_commit "$staging" "$sha"
    if [ -n "$ARTIFACT_COPY" ]; then
        # The release carries the hashed copy either way; a path that no longer holds those
        # bytes is a swap the operator has to see, not a silent success.
        if [ "$(sha256sum < "$ARTIFACT" 2>/dev/null | cut -d' ' -f1)" != "$digest" ]; then
            swapped=" artifact-swapped"
            log "the bytes at $ARTIFACT are no longer the ones this release unpacked; it carries sha256:$digest and the swap is recorded"
        fi
        rm -rf -- "$ARTIFACT_COPY"
        ARTIFACT_COPY=""
    fi

    link_shared "$staging"
    if [ "$(id -u)" = "0" ] && { [ -z "$SOURCE_OWNER" ] || needs_build "$staging"; }; then
        chown -R "$APP_USER:$APP_GROUP" "$staging"
    fi
    build "$staging"
    write_marker "$staging" "$id" "$sha" "$source" "$(date -Iseconds)"

    mv -T "$staging" "$dir"
    DISCARD="$dir"
    secure_source "$dir"
    warm_caches "$dir"
    plan_realtime "$id"
    drain_realtime
    migrate "$dir"
    publish_legal "$dir" "$id"

    local prev
    prev="$(current_id)"

    # Before the symlink moves, not after. The installer writes its target, runs the
    # host's own `nginx -t` and restores on failure, so its verdict costs nothing; run
    # after activation it turned a safe edge failure into a whole-release rollback, which
    # is how 20261222-201326-b590790 ended. The rendered fragment names no release path,
    # so it is valid against either release while the symlink still points at the old one.
    if ! install_realtime_nginx "$dir"; then
        log "realtime nginx guard refused BEFORE activation; current stays at ${prev:-none} and nothing was reloaded"
        log "if the test said \"unknown limit_conn_zone\" or \"unknown limit_req_zone\", the host's http context predates this release: install deploy/nginx/dynamic-limit-zone.conf and retry"
        record "$id" "deploy-failed realtime-nginx-preflight not-activated current:${prev:-none}"
        die "release $id failed its realtime nginx guard before activation"
    fi

    DISCARD=""
    activate "$id"

    local failed=""
    if ! reload_runtime; then
        failed="runtime reload"
    elif ! smoke; then
        failed="smoke checks"
    fi

    if [ -n "$failed" ]; then
        if [ -n "$prev" ]; then
            log "rolling back to $prev; applied migrations stay applied"
            activate "$prev"
            record "$id" "deploy-failed rolled-back-to:$prev $source$unproven$swapped"
            plan_realtime "$prev"
            local broken=""
            install_realtime_nginx "$RELEASES/$prev" optional || { log "realtime nginx guard after rollback FAILED; run scripts/install-realtime-nginx.sh by hand"; broken="$broken,realtime-nginx-failed"; }
            reload_runtime || { log "runtime reload after rollback FAILED; run scripts/verify-units.sh"; broken="$broken,reload-failed"; }
            smoke || { log "smoke checks after rollback FAILED; the previous release is not healthy either"; broken="$broken,smoke-failed"; }
            [ -z "$broken" ] || record "$prev" "rollback-from:$id ${broken#,}"
        else
            record "$id" "deploy-failed no-previous-release $source$unproven$swapped"
        fi
        die "release $id failed its $failed"
    fi

    record "$id" "deployed $source$unproven$swapped"
    prune "$id" "$prev"
    log "release $id is live"
}

cmd_rollback() {
    local active target
    active="$(current_id)"
    [ -n "$active" ] || die "no active release"
    target="${TARGET:-$(previous_id "$active")}"
    if [ -z "$target" ]; then
        local id older=""
        while IFS= read -r id; do
            [ "$id" = "$active" ] && break
            older="$older $id"
        done < <(release_ids)
        [ -z "$older" ] || die "no release before $active is fit: every older one failed or was rolled back; name one:$older"
        die "no release before $active"
    fi
    [ "$target" != "$active" ] || die "$target is already active"
    [[ "$target" =~ ^[0-9]{8}-[0-9]{6}-[0-9a-f]{7}$ ]] || die "not a release id: $target"
    [ -d "$RELEASES/$target" ] || die "no such release: $target"

    plan_realtime "$target"
    drain_realtime
    activate "$target"
    local guard=""
    if ! install_realtime_nginx "$RELEASES/$target" optional; then
        log "WARNING realtime nginx guard after rollback FAILED; the rollback goes on, run scripts/install-realtime-nginx.sh by hand"
        guard="realtime-nginx-failed"
    fi
    if ! reload_runtime; then
        record "$target" "rollback-from:$active ${guard:+$guard,}reload-failed"
        die "release $target failed its runtime reload after rollback"
    fi
    if ! smoke; then
        record "$target" "rollback-from:$active ${guard:+$guard,}smoke-failed"
        die "release $target failed its smoke checks after rollback"
    fi
    record "$target" "rollback-from:$active${guard:+ $guard}"
    log "release $target is live"
}

cmd_status() {
    local active id mark unit
    active="$(current_id)"
    echo "base:    $APP_BASE"
    echo "current: ${active:-none}"
    while IFS= read -r id; do
        mark=" "
        [ "$id" != "$active" ] || mark="*"
        printf ' %s %s  %s\n' "$mark" "$id" "$(sed -n 's/^source=//p' "$RELEASES/$id/.release" 2>/dev/null)"
    done < <(release_ids)
    for unit in $REALTIME_NAMES; do
        id="$(running_release "$unit")"
        echo "realtime: $unit runs from ${id:-an unknown release}"
    done
}

mkdir -p "$APP_BASE"
exec 9>"$APP_BASE/.release.lock"
flock -n 9 || die "another release command is running on $APP_BASE"

case "$COMMAND" in
    deploy) cmd_deploy ;;
    rollback) cmd_rollback ;;
    status) cmd_status ;;
esac
