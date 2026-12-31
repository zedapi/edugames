#!/usr/bin/env bash
set -u

cd "$(dirname "$0")/.." || exit 1
SCRIPT="$(pwd)/deploy/release.sh"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/release-test.XXXXXX")"
trap 'cat "$WORK"/*state/pid.* 2>/dev/null | xargs -r kill 2>/dev/null; rm -rf "$WORK"' EXIT

fail=0
ok() { printf 'ok   %s\n' "$1"; }
bad() { printf 'FAIL %s\n' "$1"; fail=1; }
check() {
    local name="$1"
    shift
    if "$@"; then ok "$name"; else bad "$name"; fi
}

STATE="$WORK/state"
STUBS="$WORK/stubs"
BASE="$WORK/app"
REMOTE="$WORK/remote"
mkdir -p "$STATE" "$STUBS" "$BASE/shared/storage/app/public" "$BASE/shared/acme"
echo "APP_ENV=testing" > "$BASE/shared/.env"
echo 0 > "$STATE/pending"

cat > "$STUBS/php" <<'STUB'
#!/usr/bin/env bash
[ -z "${RELEASE_GITHUB_TOKEN+x}" ] || echo "php $*" >> "$STATE/token-env"
if [ "$1" = -d ]; then
    id -un >> "$STATE/reader.log"
    echo "REVERB_APP_KEY=fixturekey0000001"
    exit 0
fi
if [ "$1" = -r ]; then
    echo "$(pwd -P) php -r" >> "$STATE/artisan.log"
    if [ -f "$STATE/php-r-fail" ]; then
        echo "PHP Fatal error: Uncaught RuntimeException: boot failed" >&2
        exit 255
    fi
    echo "offer=2026-09-18 refund=2026-09-10 privacy=2026-10-10 terms=2026-09-17 cookies=2026-08-22 "
    exit 0
fi
shift
if [ "$1" = legal:publish-version ]; then
    echo "$(pwd -P) $*" >> "$STATE/artisan.log"
    touch "$STATE/legal-pending"
    if [ "$2" = --check ]; then
        [ -s "$STATE/legal-pending" ] || exit 0
        sed 's/$/ 2026-10-10: would publish 5 locale(s), hash abc./' "$STATE/legal-pending"
        echo "1 document version(s) are not published; consent cannot be taken against them." >&2
        exit 1
    fi
    [ ! -f "$STATE/legal-publish-fail" ] || { echo "$2 2026-10-10: publish refused" >&2; exit 1; }
    grep -vx "$2" "$STATE/legal-pending" > "$STATE/legal-pending.next"
    mv "$STATE/legal-pending.next" "$STATE/legal-pending"
    echo "$2 2026-10-10: published 5 locale(s), hash abc."
    exit 0
fi
case "$1 ${2:-}" in
    "migrate:status --pending=1") exit "$(cat "$STATE/pending")" ;;
    "migrate --force") echo 0 > "$STATE/pending" ;;
    "config:cache --no-interaction")
        (umask 002 && echo '<?php return [];' > bootstrap/cache/config.php)
        if [ -f "$STATE/chdir-on-cache" ]; then
            unit="$(cat "$STATE/chdir-on-cache")"
            rm -f "$STATE/chdir-on-cache"
            pwd -P > "$STATE/chdir.$unit"
            while [ -f "$STATE/chdir.$unit" ]; do sleep 0.05; done
        fi
        ;;
esac
echo "$(pwd -P) $*" >> "$STATE/artisan.log"
STUB

cat > "$STUBS/composer" <<'STUB'
#!/usr/bin/env bash
[ -z "${RELEASE_GITHUB_TOKEN+x}" ] || echo "composer $*" >> "$STATE/token-env"
echo "composer $*" >> "$STATE/build.log"
mkdir -p vendor && touch vendor/autoload.php
STUB

cat > "$STUBS/npm" <<'STUB'
#!/usr/bin/env bash
[ -z "${RELEASE_GITHUB_TOKEN+x}" ] || echo "npm $*" >> "$STATE/token-env"
echo "npm $*" >> "$STATE/build.log"
if [ "$1 ${2:-}" = "run build" ]; then
    mkdir -p public/build && echo '{}' > public/build/manifest.json
    [ ! -f "$STATE/build-extra" ] || . "$STATE/build-extra"
fi
STUB

cat > "$STUBS/systemctl" <<'STUB'
#!/usr/bin/env bash
case "$1" in
    restart)
        if [ -f "$STATE/restart-fail" ]; then
            rm -f "$STATE/restart-fail"
            exit 1
        fi
        echo "restart $2" >> "$STATE/units.log"
        rm -f "$STATE/inactive.$2"
        if [ -f "$STATE/crash-with.$2" ]; then
            touch "$STATE/inactive.$(cat "$STATE/crash-with.$2")"
            rm -f "$STATE/crash-with.$2"
        fi
        if [ -n "${RUN_BASE:-}" ] && [ -f "$STATE/no-pid.$2" ]; then
            [ ! -f "$STATE/pid.$2" ] || kill "$(cat "$STATE/pid.$2")" 2>/dev/null
            rm -f "$STATE/pid.$2" "$STATE/no-pid.$2"
        elif [ -n "${RUN_BASE:-}" ]; then
            [ ! -f "$STATE/pid.$2" ] || kill "$(cat "$STATE/pid.$2")" 2>/dev/null
            dir="$RUN_BASE/current"
            if [ -f "$STATE/cwd.$2" ]; then
                dir="$(cat "$STATE/cwd.$2")"
                rm -f "$STATE/cwd.$2"
            fi
            (cd "$dir" && exec "$FAKE_BIN/node" -c "$FAKE_SERVER" fake-server "$STATE/chdir.$2") >/dev/null 2>&1 </dev/null 9>&- &
            echo $! > "$STATE/pid.$2"
        fi
        ;;
    is-active) [ -f "$STATE/inactive.$2" ] && echo inactive || echo active ;;
    show)
        case "$3" in
            MainPID) cat "$STATE/pid.${!#}" 2>/dev/null || echo 0 ;;
            ExecStart) echo "{ path=$FAKE_BIN/node ; argv[]=$FAKE_BIN/node realtime/server.cjs ; ignore_errors=no ; pid=0 }" ;;
            NeedDaemonReload) [ -f "$STATE/reload.${!#}" ] && echo yes || echo no ;;
        esac
        ;;
    cat)
        echo "# /etc/systemd/system/${!#}"
        cat "$STATE/unit.${!#}" 2>/dev/null || echo "ExecStart=$FAKE_BIN/node realtime/server.cjs"
        ;;
esac
STUB

REAL_MKTEMP="$(command -v mktemp)"
cat > "$STUBS/mktemp" <<STUB
#!/usr/bin/env bash
case "\$*" in
    *.realtime-units.*) [ ! -f "\$STATE/mktemp-fail" ] || exit 1 ;;
esac
exec "$REAL_MKTEMP" "\$@"
STUB

cat > "$STUBS/curl" <<'STUB'
#!/usr/bin/env bash
[ -z "${RELEASE_GITHUB_TOKEN+x}" ] || echo "curl $*" >> "$STATE/token-env"
case "${!#}" in
    */healthz)
        echo "${!#}" >> "$STATE/health.log"
        [ -f "$STATE/rooms" ] || { echo '{"ok":true}'; exit 0; }
        printf '{"ok":true,"rooms":%s}\n' "$(head -n 1 "$STATE/rooms")"
        [ "$(wc -l < "$STATE/rooms")" -le 1 ] || sed -i 1d "$STATE/rooms"
        ;;
    *check-runs*)
        printf '%s\n' "$@" > "$STATE/ci-argv"
        cat > "$STATE/ci-stdin"
        [ ! -f "$STATE/ci-down" ] || exit 1
        if [ -f "$STATE/swap-artifact" ]; then
            read -r from to < "$STATE/swap-artifact"
            cp "$from" "$to"
            rm -f "$STATE/swap-artifact"
        fi
        if [ -f "$STATE/ci-body" ]; then
            cat "$STATE/ci-body"
            exit 0
        fi
        if [ -f "$STATE/ci-fail" ]; then
            cat <<'JSON'
{"total_count":5,"check_runs":[{"id":1,"name":"deploy-artefacts","status":"completed","conclusion":"success","check_suite":{"id":7}},{"id":2,"name":"checks","status":"completed","conclusion":"success","check_suite":{"id":7}},{"id":3,"name":"browser","status":"completed","conclusion":"success","check_suite":{"id":7}},{"id":4,"name":"tests","status":"completed","conclusion":"success","check_suite":{"id":7}},{"id":9,"name":"tests","status":"completed","conclusion":"failure","check_suite":{"id":7}}]}
JSON
            exit 0
        fi
        cat <<'JSON'
{"total_count":5,"check_runs":[{"id":1,"name":"tests","status":"completed","conclusion":"failure","check_suite":{"id":7}},{"id":2,"name":"deploy-artefacts","status":"completed","conclusion":"success","check_suite":{"id":7}},{"id":3,"name":"checks","status":"completed","conclusion":"success","check_suite":{"id":7}},{"id":4,"name":"browser","status":"completed","conclusion":"success","check_suite":{"id":7}},{"id":5,"name":"tests","status":"completed","conclusion":"success","check_suite":{"id":7}}]}
JSON
        ;;
    *)
        [ ! -f "$STATE/peek-log" ] || cp "$(cat "$STATE/peek-log")" "$STATE/peeked.log"
        [ ! -f "$STATE/smoke-fail" ] || exit 1
        [ -f "$STATE/smoke-healthy-only" ] || exit 0
        read -r base id < "$STATE/smoke-healthy-only"
        [ "$(readlink "$base/current")" = "releases/$id" ]
        ;;
esac
STUB

chmod +x "$STUBS"/*
export STATE
export PATH="$STUBS:$PATH"
unset RELEASE_GITHUB_TOKEN

git init -q -b main "$REMOTE"
mkdir -p "$REMOTE/public" "$REMOTE/storage/app/public"
touch "$REMOTE/artisan" "$REMOTE/public/index.php" "$REMOTE/storage/app/public/.gitignore"
commit() {
    echo "$1" > "$REMOTE/VERSION"
    git -C "$REMOTE" add -A
    git -C "$REMOTE" -c user.name=t -c user.email=t@t commit -q -m "$1"
    git -C "$REMOTE" rev-parse HEAD
}

CONFIG="$WORK/release.conf"
cat > "$CONFIG" <<CONF
APP_BASE="$BASE"
APP_USER="$(id -un)"
SOURCE_OWNER=""
PHP_BIN="php"
BUILD_CACHE="$WORK/cache"
GIT_REMOTE="$REMOTE"
FPM_RELOAD="echo reload >> $STATE/fpm.log"
UNITS="app-queue.service app-reverb.service"
SMOKE_URLS="https://example.invalid/up"
SMOKE_ATTEMPTS=2
SMOKE_DELAY=0
KEEP_RELEASES=3
SHARED_LINKS="public/.well-known/acme-challenge=acme"
CONF
chmod 0644 "$CONFIG"

release() { bash "$SCRIPT" --config="$CONFIG" "$@" > "$STATE/last.out" 2>&1; }
active() { basename "$(readlink "$BASE/current")"; }
newest() { find "$BASE/releases" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | sort | tail -1; }
count() { find "$BASE/releases" -mindepth 1 -maxdepth 1 -type d | wc -l; }

SHA_A="$(commit a)"
check "first deploy succeeds" release deploy --ref=main
ID_A="$(active)"
check "release id carries the commit" test "${ID_A##*-}" = "${SHA_A:0:7}"
check ".env resolves to shared" test "$(cat "$BASE/current/.env")" = "APP_ENV=testing"
check "storage resolves to shared" test "$(cd "$BASE/current/storage" && pwd -P)" = "$(cd "$BASE/shared/storage" && pwd -P)"
check "public/storage resolves to shared" test "$(cd "$BASE/current/public/storage" && pwd -P)" = "$(cd "$BASE/shared/storage/app/public" && pwd -P)"
check "SHARED_LINKS entry resolves to shared" test "$(cd "$BASE/current/public/.well-known/acme-challenge" && pwd -P)" = "$(cd "$BASE/shared/acme" && pwd -P)"
check ".release records the sha" grep -qx "sha=$SHA_A" "$BASE/current/.release"
check "caches warmed inside the release" grep -q "releases/$ID_A config:cache" "$STATE/artisan.log"
check "filament optimized" grep -q "releases/$ID_A filament:optimize" "$STATE/artisan.log"
check "cached config is not world-readable" test "$(stat -c %a "$BASE/current/bootstrap/cache/config.php")" = 640
check "queue restarted from current" grep -q "releases/$ID_A queue:restart" "$STATE/artisan.log"
check "units restarted" grep -q "restart app-reverb.service" "$STATE/units.log"
check "php-fpm reloaded" grep -q reload "$STATE/fpm.log"
check "built with composer --no-dev" grep -q "composer install --no-dev" "$STATE/build.log"
check "dev node modules pruned" grep -q "npm prune --omit=dev" "$STATE/build.log"

check "token: without one curl is given no header" test ! -s "$STATE/ci-stdin"
sleep 1
commit b > /dev/null
export RELEASE_GITHUB_TOKEN='fixture-release"tok\en'
check "second deploy succeeds" release deploy --ref=main
unset RELEASE_GITHUB_TOKEN
check "token: curl reads it from standard input" grep -qxF 'header = "Authorization: Bearer fixture-release\"tok\\en"' "$STATE/ci-stdin"
check "token: no program the release runs inherits it" test ! -e "$STATE/token-env"
check "token: it is not an argument" test -z "$(grep -F fixture- "$STATE/ci-argv")"
ID_B="$(active)"
check "current moved to the new release" test "$ID_B" != "$ID_A"
check "previous release retained" test -d "$BASE/releases/$ID_A"

sleep 1
commit c > /dev/null
touch "$STATE/smoke-fail"
release deploy --ref=main
check "failed smoke exits non-zero" test $? -ne 0
check "failed smoke rolls back to the previous release" test "$(active)" = "$ID_B"
check "failed deploy is logged" grep -q "deploy-failed rolled-back-to:$ID_B" "$BASE/release.log"
rm -f "$STATE/smoke-fail"

sleep 1
commit c2 > /dev/null
touch "$STATE/restart-fail"
UNITS_BEFORE="$(wc -l < "$STATE/units.log")"
release deploy --ref=main
check "failed unit restart exits non-zero" test $? -ne 0
check "failed unit restart rolls back to the previous release" test "$(active)" = "$ID_B"
check "failed unit restart is logged" test "$(grep -c "deploy-failed rolled-back-to:$ID_B ref:main unproven:no-release-log\$" "$BASE/release.log")" = 2
check "rolled-back units restarted on the previous release" test "$(tail -n +"$((UNITS_BEFORE + 1))" "$STATE/units.log" | tail -n 2)" = "$(printf 'restart app-queue.service\nrestart app-reverb.service')"

check "rollback succeeds" release rollback
check "rollback activates the release before current" test "$(active)" = "$ID_A"
check "explicit rollback succeeds" release rollback "$ID_B"
check "explicit rollback activates the named release" test "$(active)" = "$ID_B"
touch "$STATE/restart-fail"
release rollback "$ID_A"
check "rollback with a failed unit restart exits non-zero" test $? -ne 0
check "rollback with a failed unit restart is logged" grep -q "$ID_A rollback-from:$ID_B reload-failed" "$BASE/release.log"
check "rollback back after a failed reload succeeds" release rollback "$ID_B"
release rollback ../shared
check "rollback refuses a path outside releases" test $? -ne 0
check "refused rollback leaves current alone" test "$(active)" = "$ID_B"

sleep 1
commit d > /dev/null
echo 1 > "$STATE/pending"
BEFORE="$(count)"
release deploy --ref=main
check "pending migrations without a backup are refused" test $? -ne 0
check "refused deploy leaves current alone" test "$(active)" = "$ID_B"
check "refused deploy leaves no release behind" test "$(count)" = "$BEFORE"
check "refused deploy leaves no partial directory" test -z "$(find "$BASE/releases" -maxdepth 1 -name '*.partial')"
check "refused deploy never migrated" test "$(cat "$STATE/pending")" = 1

sleep 1
commit ci-gate > /dev/null
touch "$STATE/ci-fail"
BEFORE="$(count)"
release deploy --ref=main
check "newer failed CI exits non-zero" test $? -ne 0
check "newer failed CI leaves current alone" test "$(active)" = "$ID_B"
check "newer failed CI leaves no release behind" test "$(count)" = "$BEFORE"
check "newer failed CI leaves no partial directory" test -z "$(find "$BASE/releases" -maxdepth 1 -name '*.partial')"
rm -f "$STATE/ci-fail"

# One workflow run per argument: <scope name>|<suite>|<conclusion of browser>. Later runs have newer ids.
ci_runs() {
    python3 - "$@" > "$STATE/ci-body" <<'PY'
import json, sys
runs = []
for item in sys.argv[1:]:
    scope, suite, browser = item.split("|")
    for name in (scope, "deploy-artefacts", "checks", "browser", "tests"):
        runs.append({"id": len(runs) + 1, "name": name, "status": "completed",
            "conclusion": browser if name == "browser" else "success",
            "check_suite": {"id": int(suite) if suite else None}})
print(json.dumps({"total_count": len(runs), "check_runs": runs}))
PY
}
SHORT="$(git -C "$REMOTE" rev-parse HEAD)"
ci_refuses() {
    local label="$1" message="$2"
    release deploy --ref=main
    check "$label exits non-zero" test $? -ne 0
    check "$label says why" grep -qF "refusing $SHORT: $message; nothing was deployed" "$STATE/last.out"
    check "$label leaves current alone" test "$(active)" = "$ID_B"
    check "$label leaves no release behind" test "$(count)" = "$BEFORE"
}
ci_runs 'scope (pull request)|8|success'
ci_refuses "only a green pull request run" "only a pull request run exists for this commit; CI must run on the commit itself"
ci_runs 'scope|7|failure' 'scope (pull request)|8|success'
ci_refuses "a red run hidden by a newer green pull request run" "CI browser is completed/failure"
ci_runs 'scope||success'
ci_refuses "a check-run without a check suite" "CI check-run has no numeric check suite id"
rm -f "$STATE/ci-body"

touch "$STATE/ci-down"
release deploy --ref=main
check "unreadable CI exits non-zero" test $? -ne 0
check "unreadable CI leaves current alone" test "$(active)" = "$ID_B"
check "unreadable CI leaves no release behind" test "$(count)" = "$BEFORE"
check "rollback stays allowed when CI cannot be read" release rollback "$ID_A"
check "rollback moved current while CI cannot be read" test "$(active)" = "$ID_A"
check "rollback back stays allowed when CI cannot be read" release rollback "$ID_B"
check "rollback back restored current" test "$(active)" = "$ID_B"
rm -f "$STATE/ci-down"

# A green run of the commit itself beside newer red runs of somebody's pull requests.
ci_runs 'scope|7|success' 'scope (pull request)|8|failure' 'scope (another branch)|9|failure'
check "--no-backup deploys with pending migrations, whatever newer pull request runs say" release deploy --ref=main --no-backup
rm -f "$STATE/ci-body"
check "migrations ran before activation" grep -q "migrate:status" "$STATE/artisan.log"
check "pending migrations applied" test "$(cat "$STATE/pending")" = 0
ID_D="$(active)"
check "prune keeps KEEP_RELEASES" test "$(count)" -le 3
check "prune keeps current" test -d "$BASE/releases/$ID_D"
check "prune keeps the previous release" test -d "$BASE/releases/$ID_B"

sleep 1
SHA_E="$(commit e)"
ART="$WORK/release-${SHA_E:0:7}.tar.gz"
mkdir -p "$WORK/art" && git -C "$REMOTE" archive HEAD | tar -x -C "$WORK/art"
mkdir -p "$WORK/art/vendor" "$WORK/art/public/build"
touch "$WORK/art/vendor/autoload.php" && echo '{}' > "$WORK/art/public/build/manifest.json"
echo "$SHA_E" > "$WORK/art/RELEASE_COMMIT"
tar -czf "$ART" -C "$WORK/art" .
: > "$STATE/build.log"
touch "$STATE/ci-fail"
BEFORE="$(count)"
ACTIVE="$(active)"
release deploy --artifact="$ART"
check "artifact without successful CI exits non-zero" test $? -ne 0
check "artifact without successful CI leaves current alone" test "$(active)" = "$ACTIVE"
check "artifact without successful CI leaves no release" test "$(count)" = "$BEFORE"
rm -f "$STATE/ci-fail"
check "artifact deploy succeeds" release deploy --artifact="$ART"
check "artifact deploy skips the build" test ! -s "$STATE/build.log"
check "artifact deploy is active" test "$(newest)" = "$(active)"

legal_line() { grep -n "$1" "$STATE/artisan.log" | grep "$2" | head -1 | cut -d: -f1; }
out_line() { grep -nF "$1" "$STATE/last.out" | head -1 | cut -d: -f1; }

sleep 1
commit legal-1 > /dev/null
echo privacy > "$STATE/legal-pending"
BEFORE="$(count)"
LEGAL_ACTIVE="$(active)"
release deploy --ref=main
check "legal: an unpublished version refuses the deploy" test $? -ne 0
check "legal: the refused deploy leaves current alone" test "$(active)" = "$LEGAL_ACTIVE"
check "legal: the refused deploy leaves no release behind" test "$(count)" = "$BEFORE"
check "legal: the refusal names the document and the command" grep -qF "legal: privacy is not published; publish it with: php artisan legal:publish-version privacy --apply" "$STATE/last.out"
check "legal: the refusal names the deploy flag" grep -qF "redeploy with --publish-legal=privacy" "$STATE/last.out"
check "legal: nothing was published without the flag" test "$(cat "$STATE/legal-pending")" = privacy

sleep 1
: > "$STATE/artisan.log"
release deploy --ref=main --publish-legal=privacy,nonesuch
check "legal: an unconfigured document refuses the deploy" test $? -ne 0
check "legal: an unconfigured document leaves current alone" test "$(active)" = "$LEGAL_ACTIVE"
check "legal: an unconfigured document leaves no release behind" test "$(count)" = "$BEFORE"
check "legal: an unconfigured document is named with the configured ones" grep -qF "release: --publish-legal names nonesuch, which config/legal.php does not configure (offer refund privacy terms cookies); nothing was published" "$STATE/last.out"
check "legal: an unconfigured document publishes nothing" test -z "$(grep -- "--apply" "$STATE/artisan.log")"

sleep 1
: > "$STATE/artisan.log"
touch "$STATE/php-r-fail"
release deploy --ref=main --publish-legal=privacy
check "legal: an unreadable document list refuses the deploy" test $? -ne 0
rm -f "$STATE/php-r-fail"
check "legal: an unreadable document list leaves current alone" test "$(active)" = "$LEGAL_ACTIVE"
check "legal: an unreadable document list leaves no release behind" test "$(count)" = "$BEFORE"
check "legal: an unreadable document list logs its cause" grep -qF "legal: PHP Fatal error: Uncaught RuntimeException: boot failed" "$STATE/last.out"
check "legal: an unreadable document list is named as the refusal" grep -qF "release: cannot read the configured legal documents from releases/" "$STATE/last.out"
check "legal: an unreadable document list publishes nothing" test -z "$(grep -- "--apply" "$STATE/artisan.log")"

sleep 1
touch "$STATE/legal-publish-fail"
release deploy --ref=main --publish-legal=privacy
check "legal: a failed publish refuses the deploy" test $? -ne 0
check "legal: a failed publish leaves current alone" test "$(active)" = "$LEGAL_ACTIVE"
check "legal: a failed publish leaves no release behind" test "$(count)" = "$BEFORE"
check "legal: a failed publish is logged" grep -qF "legal:publish-version privacy --apply failed" "$STATE/last.out"
rm -f "$STATE/legal-publish-fail"

sleep 1
: > "$STATE/artisan.log"
check "legal: --publish-legal deploys an unpublished version" release deploy --ref=main --publish-legal=privacy
LEGAL_ID="$(active)"
check "legal: the published release is active" test "$LEGAL_ID" != "$LEGAL_ACTIVE"
check "legal: the version was published" test ! -s "$STATE/legal-pending"
check "legal: the publish ran inside the new release" test -n "$(legal_line "releases/$LEGAL_ID legal:publish-version privacy --apply" .)"
check "legal: the publish carries no tier flag" grep -qx "$(cd "$BASE/releases/$LEGAL_ID" && pwd -P) legal:publish-version privacy --apply --no-interaction" "$STATE/artisan.log"
check "legal: the publish ran between the pending check and the final check" test "$(legal_line "legal:publish-version --check" .)" -lt "$(legal_line "legal:publish-version privacy --apply" .)" -a "$(legal_line "legal:publish-version privacy --apply" .)" -lt "$(grep -n "legal:publish-version --check" "$STATE/artisan.log" | tail -1 | cut -d: -f1)"
check "legal: the publish ran before activation" test "$(out_line "legal: publishing privacy")" -lt "$(out_line "current -> releases/$LEGAL_ID")"

sleep 1
commit legal-2 > /dev/null
: > "$STATE/artisan.log"
check "legal: a clean check deploys" release deploy --ref=main
check "legal: a clean check activates the release" test "$(active)" != "$LEGAL_ID"
check "legal: a clean check ran the check" grep -q "releases/$(active) legal:publish-version --check" "$STATE/artisan.log"
check "legal: a clean check publishes nothing" test -z "$(grep "legal:publish-version privacy" "$STATE/artisan.log")"

sleep 1
commit legal-3 > /dev/null
echo privacy > "$STATE/legal-pending"
: > "$STATE/artisan.log"
echo 1 > "$STATE/pending"
check "legal: --legal-effective-at deploys" release deploy --ref=main --publish-legal=privacy --legal-effective-at=2026-10-11 --no-backup
check "legal: the publish runs after the migrations" test "$(legal_line "migrate --force" .)" -lt "$(legal_line "legal:publish-version privacy --apply" .)"
check "legal: --legal-effective-at reaches the publish as --effective-at" grep -q "releases/$(active) legal:publish-version privacy --apply --effective-at=2026-10-11 --no-interaction\$" "$STATE/artisan.log"
check "legal: the effective date is logged" grep -qF "legal: publishing privacy effective 2026-10-11" "$STATE/last.out"
BEFORE="$(count)"
release deploy --ref=main --legal-effective-at=2026-10-11
check "legal: --legal-effective-at without --publish-legal is refused" grep -qF "release: --legal-effective-at needs --publish-legal" "$STATE/last.out"
release deploy --ref=main --publish-legal=privacy --legal-effective-at=11.10.2026
check "legal: a malformed --legal-effective-at is refused" grep -qF "release: --legal-effective-at takes a YYYY-MM-DD date: 11.10.2026" "$STATE/last.out"
release deploy --ref=main --publish-legal=privacy --legal-effective-at="2026-10-11 --material-change"
check "legal: --legal-effective-at cannot carry another option" grep -qF "release: --legal-effective-at takes a YYYY-MM-DD date" "$STATE/last.out"
sleep 1
: > "$STATE/artisan.log"
check "legal: a re-run naming an already published version deploys" release deploy --ref=main --publish-legal=privacy --legal-effective-at=2026-10-11
check "legal: the published version is not published again" test -z "$(grep -- "--apply" "$STATE/artisan.log")"
check "legal: the skip is logged" grep -qF "legal: privacy is already published or cannot be published as it stands; not publishing it again" "$STATE/last.out"
BEFORE="$(count)"
for early in 2026-10-09 2025-10-11; do
    sleep 1
    release deploy --ref=main --publish-legal=privacy --legal-effective-at="$early"
    check "legal: --legal-effective-at=$early before the version label is refused" grep -qF "release: --legal-effective-at=$early is earlier than privacy version 2026-10-10; nothing was published" "$STATE/last.out"
done
check "legal: an effective date before the label builds nothing" test "$(count)" = "$BEFORE"
for impossible in 2026-02-30 2026-00-10 2026-13-01 2027-02-29; do
    release deploy --ref=main --publish-legal=privacy --legal-effective-at="$impossible"
    check "legal: --legal-effective-at=$impossible is refused as no calendar date" grep -qF "release: --legal-effective-at is not a calendar date: $impossible" "$STATE/last.out"
done
check "legal: refused --legal-effective-at values build nothing" test "$(count)" = "$BEFORE"

: > "$STATE/artisan.log"
echo privacy > "$STATE/legal-pending"
check "legal: rollback ignores an unpublished version" release rollback
check "legal: rollback runs no legal command" test -z "$(grep legal: "$STATE/artisan.log")"
release rollback --publish-legal=privacy
check "legal: --publish-legal is refused on rollback" test $? -ne 0
for bad in "--apply" "-privacy" "privacy,--apply" "Privacy"; do
    release deploy --ref=main --publish-legal="$bad"
    check "legal: --publish-legal refuses '$bad' before building" test $? -ne 0
    check "legal: '$bad' is refused by the key pattern" grep -qF "release: --publish-legal takes document keys separated by commas" "$STATE/last.out"
done
: > "$STATE/legal-pending"
sleep 1
check "legal: deploy after the rollback succeeds" release deploy --ref=main

OLDEST="$(find "$BASE/releases" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | sort | head -1)"
check "rollback to the oldest release succeeds" release rollback "$OLDEST"
sleep 1
commit f > /dev/null
check "deploy from the oldest release succeeds" release deploy --ref=main
check "prune keeps the previous release when it is the oldest" test -d "$BASE/releases/$OLDEST"

bash "$SCRIPT" --config="$CONFIG" status > "$STATE/status.out" 2>&1
check "status marks the active release" grep -q "\* $(active)" "$STATE/status.out"

exec 8>"$BASE/.release.lock"
flock 8
release status
check "a held lock refuses a second command" test $? -ne 0
exec 8>&-

chmod 0666 "$CONFIG"
release status
check "a world-writable config is refused" test $? -ne 0
chmod 0644 "$CONFIG"

PV_BASE="$WORK/pv"
PV_CONFIG="$WORK/proven-staging.conf"
PR_BASE="$WORK/pr"
PR_CONFIG="$WORK/proven-production.conf"
pv_config() {
    local file="$1" base="$2" proof="$3"
    mkdir -p "$base/shared/storage/app/public" "$base/shared/acme"
    echo "APP_ENV=testing" > "$base/shared/.env"
    sed "s|^APP_BASE=.*|APP_BASE=\"$base\"|; s|^FPM_RELOAD=.*|FPM_RELOAD=\"test ! -f $STATE/fpm-fail\"|" "$CONFIG" > "$file"
    [ -z "$proof" ] || echo "REQUIRE_RELEASED_IN=\"$proof\"" >> "$file"
    chmod 0644 "$file"
}
pv() { bash "$SCRIPT" --config="$PV_CONFIG" "$@" > "$STATE/last.out" 2>&1; }
pr() { bash "$SCRIPT" --config="$PR_CONFIG" "$@" > "$STATE/last.out" 2>&1; }
pv_active() { basename "$(readlink "$PV_BASE/current")"; }
pr_active() { basename "$(readlink "$PR_BASE/current")"; }
releases_in() { find "$1/releases" -mindepth 1 -maxdepth 1 -type d | wc -l; }
printed() { grep -qF -- "$1" "$STATE/last.out"; }
logged() { grep -q -- "$1\$" "$2/release.log"; }
pv_config "$PV_CONFIG" "$PV_BASE" ""

check "proven: first deploy succeeds" pv deploy --ref=main
PV_A="$(pv_active)"
sleep 1
commit pv-b > /dev/null
echo "$PV_BASE $PV_A" > "$STATE/smoke-healthy-only"
pv deploy --ref=main
check "auto-rollback: an unhealthy new release exits non-zero" test $? -ne 0
rm -f "$STATE/smoke-healthy-only"
PV_B="$(find "$PV_BASE/releases" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | sort | tail -1)"
check "auto-rollback: a healthy previous release is recorded with the source" logged " $PV_B deploy-failed rolled-back-to:$PV_A ref:main unproven:no-release-log" "$PV_BASE"
check "auto-rollback: a healthy previous release gets one line" test "$(grep -c " $PV_B deploy-failed " "$PV_BASE/release.log")" = 1
sleep 1
commit pv-c > /dev/null
check "proven: third deploy succeeds" pv deploy --ref=main
PV_C="$(pv_active)"
check "default rollback succeeds after a failed release" pv rollback
check "default rollback skips the failed release" test "$(pv_active)" = "$PV_A"
check "explicit rollback to a failed release succeeds" pv rollback "$PV_B"
check "explicit rollback activates the failed release" test "$(pv_active)" = "$PV_B"
pv rollback "$PV_C"

sleep 1
commit pv-d > /dev/null
touch "$STATE/smoke-fail"
pv deploy --ref=main
check "auto-rollback: a failing smoke after it exits non-zero" test $? -ne 0
rm -f "$STATE/smoke-fail"
PV_D="$(find "$PV_BASE/releases" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | sort | tail -1)"
check "auto-rollback: a failing smoke after it leaves the previous release active" test "$(pv_active)" = "$PV_C"
check "auto-rollback: the failure line precedes the checks' result" logged " $PV_D deploy-failed rolled-back-to:$PV_C ref:main unproven:no-release-log" "$PV_BASE"
check "auto-rollback: a failing smoke is recorded against the release it returned to" logged " $PV_C rollback-from:$PV_D smoke-failed" "$PV_BASE"
check "auto-rollback: a failing smoke is reported" printed "smoke checks after rollback FAILED; the previous release is not healthy either"
check "auto-rollback: the deploy still names its own failure" printed "release: release $PV_D failed its smoke checks"

sleep 1
commit pv-e > /dev/null
touch "$STATE/smoke-fail" "$STATE/fpm-fail"
pv deploy --ref=main
check "auto-rollback: a failing reload and smoke exit non-zero" test $? -ne 0
rm -f "$STATE/smoke-fail" "$STATE/fpm-fail"
PV_E="$(find "$PV_BASE/releases" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | sort | tail -1)"
check "auto-rollback: every failure after it is recorded against that release" logged " $PV_C rollback-from:$PV_E reload-failed,smoke-failed" "$PV_BASE"

SHORT_E="${SHA_E:0:7}"
artifact() {
    local out="$WORK/art-$1/release-${3:0:7}.tar.gz"
    mkdir -p "$WORK/art-$1"
    rm -f "$WORK/art/RELEASE_COMMIT"
    [ -z "$2" ] || printf "$2" > "$WORK/art/RELEASE_COMMIT"
    tar -czf "$out" -C "$WORK/art" .
    printf '%s' "$out"
}
sum_of() { sha256sum "$1" | cut -d' ' -f1; }
ART_NONE="$(artifact none "" "$SHA_E")"
ART_OTHER="$(artifact other "$SHA_A\n" "$SHA_E")"
ART_SHORT="$(artifact short "${SHA_E:0:39}\n" "$SHA_E")"
ART_LINES="$(artifact lines "$SHA_E\n\n" "$SHA_E")"
ART_TAIL="$(artifact tail "$SHA_E extra\n" "$SHA_E")"
ART_GOOD="$(artifact good "$SHA_E\n" "$SHA_E")"
ART_BARE="$(artifact bare "$SHA_E" "$SHA_E")"
ART_NEXT="$(artifact next "$SHA_A\n" "$SHA_A")"
echo changed > "$WORK/art/VERSION"
ART_CHANGED="$(artifact changed "$SHA_E\n" "$SHA_E")"

PV_ACTIVE="$(pv_active)"
BEFORE="$(releases_in "$PV_BASE")"
for case in none:"$ART_NONE" other:"$ART_OTHER" short:"$ART_SHORT" lines:"$ART_LINES" tail:"$ART_TAIL"; do
    name="${case%%:*}"
    sleep 1
    pv deploy --artifact="${case#*:}"
    check "commit: '$name' RELEASE_COMMIT is refused" test $? -ne 0
    check "commit: '$name' refusal names the sha and the rebuild" printed "release: the artifact is named for $SHORT_E but its RELEASE_COMMIT is missing, malformed or another commit's; rebuild it with the Release workflow, or deploy a commit older than this check with --ref=<sha>, adding --unproven=<reason> where a release log is required"
    check "commit: '$name' leaves current alone" test "$(pv_active)" = "$PV_ACTIVE"
    check "commit: '$name' leaves no release" test "$(releases_in "$PV_BASE")" = "$BEFORE"
    check "commit: '$name' leaves no partial directory" test -z "$(find "$PV_BASE/releases" -maxdepth 1 -name '*.partial')"
done

sleep 1
check "commit: RELEASE_COMMIT without a trailing newline deploys" pv deploy --artifact="$ART_BARE"
sleep 1
check "digest: artifact deploy succeeds" pv deploy --artifact="$ART_GOOD"
PV_GOOD="$(pv_active)"
GOOD_SOURCE="artifact:release-$SHORT_E.tar.gz sha256:$(sum_of "$ART_GOOD")"
check "digest: the success line carries the artifact sha256" logged " $PV_GOOD deployed $GOOD_SOURCE unproven:no-release-log" "$PV_BASE"
check "digest: .release carries the same source" grep -qx "source=$GOOD_SOURCE" "$PV_BASE/current/.release"
pv status
check "digest: status prints the source" printed "$PV_GOOD  $GOOD_SOURCE"

pv_config "$PR_CONFIG" "$PR_BASE" "$PV_BASE/release.log"
check "proof: a released artifact deploys" pr deploy --artifact="$ART_GOOD"
PR_FIRST="$(pr_active)"
check "proof: a proven deploy is not marked unproven" logged " $PR_FIRST deployed $GOOD_SOURCE" "$PR_BASE"

refused() {
    local label="$1" message="$2" before active
    shift 2
    sleep 1
    before="$(releases_in "$PR_BASE")"
    active="$(pr_active)"
    pr "$@"
    check "$label is refused" test $? -ne 0
    check "$label says why" printed "$message"
    check "$label leaves current alone" test "$(pr_active)" = "$active"
    check "$label leaves no release" test "$(releases_in "$PR_BASE")" = "$before"
}
touch "$STATE/ci-down"
pr deploy --artifact="$ART_NEXT"
check "proof: the refusal comes before CI is asked" printed "has no deploy of release-${SHA_A:0:7}.tar.gz"
rm -f "$STATE/ci-down"
refused "proof: --ref" "production takes the artifact staging ran, not --ref; nothing was deployed" deploy --ref=main
refused "proof: an artifact staging never ran" "has no deploy of release-${SHA_A:0:7}.tar.gz with sha256:$(sum_of "$ART_NEXT"); nothing was deployed" deploy --artifact="$ART_NEXT"
refused "proof: the same name with another sha256" "has no deploy of release-$SHORT_E.tar.gz with sha256:$(sum_of "$ART_CHANGED"); nothing was deployed" deploy --artifact="$ART_CHANGED"
pv_config "$PR_CONFIG" "$PR_BASE" "$WORK/missing.log"
refused "proof: an unreadable release log" "cannot read the release log $WORK/missing.log; nothing was deployed" deploy --artifact="$ART_GOOD"

check "log: a new release log is mode 0644" test "$(stat -c %a "$PV_BASE/release.log")" = 644
WATCHED="$WORK/watched/release.log"
mkdir -p "$WORK/watched"
cp "$PV_BASE/release.log" "$WATCHED"
chmod 0644 "$WATCHED"
pv_config "$PR_CONFIG" "$PR_BASE" "$WATCHED"
sleep 1
check "log: a 0644 release log is accepted" pr deploy --artifact="$ART_GOOD"
repaired() {
    local label="$1" command
    command="$(sed -n 's/^.*Check its lines, then run: //p' "$STATE/last.out")"
    check "$label names a repair" test -n "$command"
    eval "$command"
    sleep 1
    check "$label is accepted after that command" pr deploy --artifact="$ART_GOOD"
    check "$label is a 0644 regular file after it" test "$(stat -c '%F %a' "$WATCHED")" = "regular file 644"
}
chmod 0664 "$WATCHED"
refused "log: a group-writable release log" "mode 664) must be a regular file, owned by root or the invoking user and not writable by group or others; nothing was deployed" deploy --artifact="$ART_GOOD"
repaired "log: a group-writable release log"
chmod 0646 "$WATCHED"
refused "log: a world-writable release log" "mode 646) must be a regular file" deploy --artifact="$ART_GOOD"
chmod 0644 "$WATCHED"
if command -v setfacl >/dev/null 2>&1 && setfacl -m u:65534:rw "$WATCHED" 2>/dev/null; then
    refused "log: a release log an access list opens for writing" "mode 664) must be a regular file" deploy --artifact="$ART_GOOD"
    repaired "log: a release log an access list opens for writing"
    check "log: the repair removes the access list" test -z "$(getfacl -cp "$WATCHED" | grep '^user:[^:]')"
    mkdir -p "$WORK/acl-base/shared/storage/app/public"
    setfacl -d -m u:65534:rwx "$WORK/acl-base"
    pv_config "$WORK/acl.conf" "$WORK/acl-base" ""
    bash "$SCRIPT" --config="$WORK/acl.conf" deploy --ref=main > "$STATE/last.out" 2>&1
    check "log: a new release log under a default access list is mode 0644" test "$(stat -c %a "$WORK/acl-base/release.log")" = 644
else
    echo "skip log: the access list cases need setfacl and a filesystem that keeps access lists"
fi
mv "$WATCHED" "$WATCHED.real"
ln -s release.log.real "$WATCHED"
refused "log: a linked release log" "(symbolic link, " deploy --artifact="$ART_GOOD"
repaired "log: a linked release log"
rm -f "$WATCHED.real"
if [ "$(id -u)" = 0 ]; then
    chown 65534 "$WATCHED"
    refused "log: a release log another user owns" "mode 644) must be a regular file, owned by root or the invoking user" deploy --artifact="$ART_GOOD"
    repaired "log: a release log another user owns"
else
    echo "skip log: the owner case needs root to chown"
fi
pv_config "$PR_CONFIG" "$PR_BASE" "$WORK/missing.log"
PR_FIRST="$(pr_active)"

sleep 1
check "proof: rollback setup deploys a second release" pr deploy --artifact="$ART_GOOD" --unproven=missing-log
PR_SECOND="$(pr_active)"
check "proof: rollback ignores a missing release log" pr rollback
check "proof: rollback moved current with a missing release log" test "$(pr_active)" = "$PR_FIRST"
check "proof: status ignores a missing release log" pr status
pv_config "$PR_CONFIG" "$PR_BASE" "relative/release.log"
refused "proof: a relative release log path" "REQUIRE_RELEASED_IN must be an absolute path; nothing was deployed" deploy --artifact="$ART_GOOD"
check "proof: status ignores a relative release log path" pr status
check "proof: rollback ignores a relative release log path" pr rollback "$PR_SECOND"
check "proof: rollback back to the first release" pr rollback "$PR_FIRST"
pv_config "$PR_CONFIG" "$PR_BASE" "$PV_BASE/release.log"

sleep 1
check "proof: staging deploys the next artifact" pv deploy --artifact="$ART_NEXT"
PV_NEXT="$(pv_active)"
check "proof: staging rolls it back" pv rollback
refused "proof: a release later rolled back" "release $PV_NEXT of release-${SHA_A:0:7}.tar.gz failed or was rolled back in $PV_BASE/release.log; nothing was deployed" deploy --artifact="$ART_NEXT"
sleep 1
check "proof: staging deploys it again" pv deploy --artifact="$ART_NEXT"
sleep 1
check "proof: an artifact deployed again after a rollback deploys" pr deploy --artifact="$ART_NEXT"

sleep 1
check "unproven: a valid reason deploys an unproven artifact" pr deploy --artifact="$ART_CHANGED" --unproven=owner:hotfix-1
check "unproven: the reason is logged" logged " $(pr_active) deployed artifact:release-$SHORT_E.tar.gz sha256:$(sum_of "$ART_CHANGED") unproven:owner:hotfix-1" "$PR_BASE"
sleep 1
check "unproven: a proven artifact deploys with the option" pr deploy --artifact="$ART_GOOD" --unproven=owner:hotfix-2
check "unproven: the option is logged even when not needed" logged " $(pr_active) deployed $GOOD_SOURCE unproven:owner:hotfix-2" "$PR_BASE"
sleep 1
check "unproven: --ref deploys with a reason" pr deploy --ref=main --unproven=owner:hotfix-3
check "unproven: the --ref reason is logged" logged " $(pr_active) deployed ref:main unproven:owner:hotfix-3" "$PR_BASE"
sleep 1
check "unproven: staging accepts the option" pv deploy --artifact="$ART_GOOD" --unproven=owner:hotfix-4
check "unproven: a host without the requirement logs it too" logged " $(pv_active) deployed $GOOD_SOURCE unproven:owner:hotfix-4" "$PV_BASE"
check "notice: a host without the requirement says it checks nothing" printed "REQUIRE_RELEASED_IN is not set; not checking what another host released"
sleep 1
check "notice: a host without the requirement deploys" pv deploy --artifact="$ART_GOOD"
check "notice: and marks its own line unchecked" logged " $(pv_active) deployed $GOOD_SOURCE unproven:no-release-log" "$PV_BASE"
sleep 1
check "notice: a skipped proof deploys" pr deploy --artifact="$ART_CHANGED" --unproven=owner:hotfix-6
check "notice: a skipped proof names the log it did not read" printed "--unproven=owner:hotfix-6; not checking $PV_BASE/release.log for what another host released"
check "notice: a skipped proof keeps its own reason" logged " $(pr_active) deployed artifact:release-$SHORT_E.tar.gz sha256:$(sum_of "$ART_CHANGED") unproven:owner:hotfix-6" "$PR_BASE"
sleep 1
check "notice: a proven deploy succeeds" pr deploy --artifact="$ART_GOOD"
check "notice: a host with the requirement does not say it" test -z "$(grep -F "REQUIRE_RELEASED_IN is not set" "$STATE/last.out")"

for bad in "" short "has space in it" -leading-dash "$(printf 'x%.0s' $(seq 1 81))"; do
    refused "unproven: reason '$bad'" "release: --unproven takes a reason of 8 to 80 characters" deploy --artifact="$ART_CHANGED" --unproven="$bad"
done
pr rollback --unproven=owner:hotfix-5
check "unproven: refused on rollback" printed "release: --unproven applies to deploy only"
pr status --unproven=owner:hotfix-5
check "unproven: refused on status" printed "release: --unproven applies to deploy only"
sleep 1
touch "$STATE/ci-fail"
refused "unproven: a failed CI" "release: refusing $SHORT_E: CI tests is completed/failure; nothing was deployed" deploy --artifact="$ART_CHANGED" --unproven=owner:hotfix-6
rm -f "$STATE/ci-fail"
refused "unproven: an artifact without RELEASE_COMMIT" "rebuild it with the Release workflow" deploy --artifact="$ART_NONE" --unproven=owner:hotfix-7

newest_in() { find "$1/releases" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | sort | tail -1; }
staging_host() {
    PV_BASE="$WORK/$1"
    PV_CONFIG="$WORK/$1.conf"
    pv_config "$PV_CONFIG" "$PV_BASE" ""
    sed -i 's/^KEEP_RELEASES=.*/KEEP_RELEASES=10/' "$PV_CONFIG"
}
pv_next() {
    sleep 1
    pv deploy --ref=main
}
pv_broken() {
    sleep 1
    echo "$PV_BASE $(pv_active)" > "$STATE/smoke-healthy-only"
    pv deploy "$@"
    local status=$?
    rm -f "$STATE/smoke-healthy-only"
    return "$status"
}

pv_broken_rollback() {
    touch "$STATE/smoke-fail"
    pv rollback "$1"
    local status=$?
    rm -f "$STATE/smoke-fail"
    [ "$status" -ne 0 ] && [ "$(pv_active)" = "$1" ]
}

staging_host fit-a
check "fit: first deploy" pv_next
FIT_A="$(pv_active)"
check "fit: second deploy" pv_next
FIT_B="$(pv_active)"
check "fit: rollback to the first" pv rollback "$FIT_A"
check "fit: third deploy" pv_next
check "fit: bare rollback after a rollback succeeds" pv rollback
check "fit: bare rollback skips the release rolled back earlier" test "$(pv_active)" = "$FIT_A"

staging_host fit-b
check "forward: first deploy" pv_next
FIT_A="$(pv_active)"
check "forward: second deploy" pv_next
FIT_B="$(pv_active)"
check "forward: rollback to the first" pv rollback "$FIT_A"
check "forward: move forward to the second" pv rollback "$FIT_B"
check "forward: bare rollback succeeds" pv rollback
check "forward: a release left by a move forward is still a default target" test "$(pv_active)" = "$FIT_A"

staging_host fit-c
check "cleared: first deploy" pv_next
pv_broken --ref=main
FIT_B="$(newest_in "$PV_BASE")"
check "cleared: explicit rollback to the failed release" pv rollback "$FIT_B"
check "cleared: next deploy" pv_next
check "cleared: bare rollback succeeds" pv rollback
check "cleared: a clean explicit rollback makes a failed release a default target" test "$(pv_active)" = "$FIT_B"
pv_broken --ref=main
FIT_D="$(newest_in "$PV_BASE")"
touch "$STATE/smoke-fail"
pv rollback "$FIT_D"
check "cleared: explicit rollback with failing smoke exits non-zero" test $? -ne 0
rm -f "$STATE/smoke-fail"
check "cleared: deploy after the failed rollback" pv_next
check "cleared: bare rollback after it succeeds" pv rollback
check "cleared: a release whose rollback failed smoke is not a default target" test "$(pv_active)" = "$FIT_B"

staging_host fit-d
check "unfit: first deploy" pv_next
FIT_A="$(pv_active)"
pv_broken --ref=main
FIT_B="$(newest_in "$PV_BASE")"
check "unfit: third deploy" pv_next
FIT_C="$(pv_active)"
touch "$STATE/smoke-fail"
pv rollback "$FIT_A"
rm -f "$STATE/smoke-fail"
check "unfit: move forward again" pv rollback "$FIT_C"
pv rollback
check "unfit: bare rollback with only unfit older releases is refused" test $? -ne 0
check "unfit: the refusal names the older releases" printed "release: no release before $FIT_C is fit: every older one failed or was rolled back; name one: $FIT_A $FIT_B"
check "unfit: the refusal leaves current alone" test "$(pv_active)" = "$FIT_C"

staging_host oldest
check "oldest: first deploy" pv_next
pv rollback
check "oldest: with no older release the refusal is unchanged" grep -qx "release: no release before $(pv_active)" "$STATE/last.out"

staging_host first-fails
touch "$STATE/smoke-fail"
pv deploy --ref=main --unproven=owner:first-1
rm -f "$STATE/smoke-fail"
check "failed line: without a previous release it carries the source" logged " $(newest_in "$PV_BASE") deploy-failed no-previous-release ref:main unproven:owner:first-1" "$PV_BASE"

staging_host prune-order
sed -i 's/^KEEP_RELEASES=.*/KEEP_RELEASES=4/' "$PV_CONFIG"
check "prune order: first deploy" pv_next
PRUNE_A="$(pv_active)"
check "prune order: second deploy" pv_next
PRUNE_B="$(pv_active)"
pv_broken --ref=main
PRUNE_BAD="$(newest_in "$PV_BASE")"
check "prune order: a healthy deploy within the limit" pv_next
PRUNE_C="$(pv_active)"
check "prune order: the failed release is kept while there is room" test -d "$PV_BASE/releases/$PRUNE_BAD"
check "prune order: a deploy over the limit" pv_next
check "prune order: the failed release goes first" test ! -e "$PV_BASE/releases/$PRUNE_BAD"
check "prune order: the older healthy releases stay" test -d "$PV_BASE/releases/$PRUNE_A" -a -d "$PV_BASE/releases/$PRUNE_B"
check "prune order: the next deploy over the limit" pv_next
PRUNE_E="$(pv_active)"
check "prune order: without a failed release the oldest goes" test ! -e "$PV_BASE/releases/$PRUNE_A"
check "prune order: KEEP_RELEASES still bounds the number" test "$(releases_in "$PV_BASE")" = 4
check "prune order: rollback to a release that fails its checks" pv_broken_rollback "$PRUNE_B"
check "prune order: a deploy from an unfit release" pv_next
check "prune order: an unfit previous release is kept" test -d "$PV_BASE/releases/$PRUNE_B"
check "prune order: the release it was rolled back from goes instead" test ! -e "$PV_BASE/releases/$PRUNE_E" -a -d "$PV_BASE/releases/$PRUNE_C"

staging_host proof-staging
pv_config "$PR_CONFIG" "$PR_BASE" "$PV_BASE/release.log"
sleep 1
check "forward proof: staging deploys the older artifact" pv deploy --artifact="$ART_GOOD"
STAGE_OLD="$(pv_active)"
sleep 1
check "forward proof: staging deploys the newer artifact" pv deploy --artifact="$ART_NEXT"
STAGE_NEW="$(pv_active)"
check "forward proof: staging rolls back" pv rollback "$STAGE_OLD"
refused "forward proof: the rolled-back artifact" "release $STAGE_NEW of release-${SHA_A:0:7}.tar.gz failed or was rolled back in $PV_BASE/release.log; nothing was deployed" deploy --artifact="$ART_NEXT"
check "forward proof: staging moves forward again" pv rollback "$STAGE_NEW"
sleep 1
check "forward proof: the artifact deploys again" pr deploy --artifact="$ART_NEXT"
touch "$STATE/smoke-fail"
pv rollback "$STAGE_OLD"
rm -f "$STATE/smoke-fail"
refused "forward proof: a rollback that failed smoke" "release $STAGE_OLD of release-$SHORT_E.tar.gz failed or was rolled back" deploy --artifact="$ART_GOOD"
check "forward proof: staging returns to the newer artifact" pv rollback "$STAGE_NEW"

mkdir -p "$WORK/art-renamed"
ART_RENAMED="$WORK/art-renamed/release-${SHA_E:0:12}.tar.gz"
cp "$ART_GOOD" "$ART_RENAMED"
check "name proof: staging redeploys the artifact" pv deploy --artifact="$ART_GOOD"
refused "name proof: the same bytes under another name" "has no deploy of release-${SHA_E:0:12}.tar.gz with sha256:$(sum_of "$ART_GOOD"); nothing was deployed" deploy --artifact="$ART_RENAMED"

printf '2026-01-01T00:00:00+0000 20260101-000000-%s deployed artifact:release-%s.tar.gz\n' "$SHORT_E" "$SHORT_E" > "$WORK/old-format.log"
pv_config "$PR_CONFIG" "$PR_BASE" "$WORK/old-format.log"
refused "old format: a line without sha256" "has no deploy of release-$SHORT_E.tar.gz with sha256:$(sum_of "$ART_GOOD"); nothing was deployed" deploy --artifact="$ART_GOOD"
pv_config "$PR_CONFIG" "$PR_BASE" "$PV_BASE/release.log"

STAGE_PREV="$(pv_active)"
echo "$PV_BASE/release.log" > "$STATE/peek-log"
pv_broken --artifact="$ART_CHANGED" --unproven=owner:broken-1
check "failed line: the staging deploy fails" test $? -ne 0
rm -f "$STATE/peek-log"
STAGE_BAD="$(newest_in "$PV_BASE")"
FAILED_LINE=" $STAGE_BAD deploy-failed rolled-back-to:$STAGE_PREV artifact:release-$SHORT_E.tar.gz sha256:$(sum_of "$ART_CHANGED") unproven:owner:broken-1"
check "failed line: it carries the artifact, sha256 and reason" logged "$FAILED_LINE" "$PV_BASE"
check "failed line: it is written before the checks after the rollback" grep -q -- "$FAILED_LINE\$" "$STATE/peeked.log"
refused "failed proof: an artifact that failed on staging" "release $STAGE_BAD of release-$SHORT_E.tar.gz failed or was rolled back in $PV_BASE/release.log; nothing was deployed" deploy --artifact="$ART_CHANGED"
check "failed proof: the refusal leaves no hashed copy" test -z "$(find "$PR_BASE" -maxdepth 1 -name '.artifact.*')"

mkdir -p "$WORK/art-swap"
ART_SWAP="$WORK/art-swap/release-$SHORT_E.tar.gz"
cp "$ART_GOOD" "$ART_SWAP"
echo "$ART_CHANGED $ART_SWAP" > "$STATE/swap-artifact"
sleep 1
check "swap: an artifact replaced after its digest is read still deploys" pr deploy --artifact="$ART_SWAP"
check "swap: the artifact at the path was replaced" cmp -s "$ART_SWAP" "$ART_CHANGED"
check "swap: the release holds the hashed bytes, not the replacement" test "$(cat "$PR_BASE/current/VERSION" 2>/dev/null)" != changed
check "swap: the recorded sha256 is the hashed one" logged " $(pr_active) deployed artifact:release-$SHORT_E.tar.gz sha256:$(sum_of "$ART_GOOD") artifact-swapped" "$PR_BASE"
check "swap: the deploy names the path that no longer holds those bytes" printed "the bytes at $ART_SWAP are no longer the ones this release unpacked"
check "swap: no hashed copy is left behind" test -z "$(find "$PR_BASE" -maxdepth 1 -name '.artifact.*')"
check "swap: no partial directory" test -z "$(find "$PR_BASE/releases" -maxdepth 1 -name '*.partial')"

sleep 1
check "swap: a deploy whose artifact nothing touched succeeds" pr deploy --artifact="$ART_GOOD"
check "swap: an untouched artifact is not recorded as swapped" logged " $(pr_active) deployed artifact:release-$SHORT_E.tar.gz sha256:$(sum_of "$ART_GOOD")" "$PR_BASE"
check "swap: it says nothing about a swap" test "$(grep -c 'no longer the ones this release unpacked' "$STATE/last.out")" = 0

sleep 1
STAGE_HELD="$(pv_active)"
touch "$STATE/smoke-fail"
pv deploy --artifact="$ART_NEXT"
check "unfit target: a deploy whose rollback is also unhealthy fails" test $? -ne 0
rm -f "$STATE/smoke-fail"
STAGE_WORSE="$(newest_in "$PV_BASE")"
check "unfit target: the post-rollback failure names the release it returned to" logged " $STAGE_HELD rollback-from:$STAGE_WORSE smoke-failed" "$PV_BASE"
check "unfit target: it is not written under the failed release" test -z "$(grep -F " $STAGE_WORSE deploy-failed rolled-back-to:$STAGE_HELD smoke-failed" "$PV_BASE/release.log")"
refused "unfit target: the artifact of a release staging found unhealthy" "release $STAGE_HELD of release-$SHORT_E.tar.gz failed or was rolled back in $PV_BASE/release.log; nothing was deployed" deploy --artifact="$ART_GOOD"

check "config: production requires the staging release log" grep -qx 'REQUIRE_RELEASED_IN="/www/wwwroot/lara-edugames/release.log"' deploy/release/edugames.uz.conf
check "config: production restarts the online room server before the queue" grep -q '^UNITS="edugames-game-online.service ' deploy/release/edugames.uz.conf
check "config: staging restarts the online room server before the queue" grep -q '^UNITS="lara-edugames-game-online.service ' deploy/release/lara.edugames.uz.conf

put() {
    mkdir -p "$(dirname "$REMOTE/$1")"
    printf '%s\n' "$2" > "$REMOTE/$1"
    commit "$1=$2" > /dev/null
}
RT_BASE="$WORK/rt"
RT_CONFIG="$WORK/realtime.conf"
mkdir -p "$RT_BASE/shared/storage/app/public"
echo "APP_ENV=testing" > "$RT_BASE/shared/.env"
export RUN_BASE="$RT_BASE"
export FAKE_BIN="$WORK/fake-bin"
mkdir -p "$FAKE_BIN/a" "$FAKE_BIN/b"
cp "$(command -v bash)" "$FAKE_BIN/a/node"
cp "$(command -v bash)" "$FAKE_BIN/b/node"
ln -s a/node "$FAKE_BIN/node"
export FAKE_SERVER='trap "exit 0" TERM; while :; do if [ -f "$1" ]; then cd "$(cat "$1")" && rm -f "$1"; fi; sleep 0.1; done'
rt_config() {
    cat > "$RT_CONFIG" <<CONF
APP_BASE="$RT_BASE"
APP_USER="$(id -un)"
SOURCE_OWNER=""
PHP_BIN="php"
BUILD_CACHE="$WORK/cache"
GIT_REMOTE="$REMOTE"
UNITS="app-queue.service app-reverb.service app-game.service"
REALTIME_UNITS="app-game.service=http://127.0.0.1:9/healthz"
REALTIME_DRAIN_SECONDS=$1
REALTIME_DRAIN_INTERVAL=1
SMOKE_URLS="https://example.invalid/up"
SMOKE_ATTEMPTS=1
SMOKE_DELAY=0
KEEP_RELEASES=3
CONF
    chmod 0644 "$RT_CONFIG"
}
rt() { : > "$STATE/units.log"; timeout 60 bash "$SCRIPT" --config="$RT_CONFIG" "$@" > "$STATE/rt.out" 2>&1; }
rt_active() { basename "$(readlink "$RT_BASE/current")"; }
game_release() { basename "$(readlink "/proc/$(cat "$STATE/pid.app-game.service")/cwd")"; }
restarted() { grep -qx "restart $1" "$STATE/units.log"; }
kept() { ! grep -qx "restart $1" "$STATE/units.log"; }
said() { grep -qF "$1" "$STATE/rt.out"; }
line_of() { grep -nF "$1" "$STATE/rt.out" | head -1 | cut -d: -f1; }

rt_config 0
put realtime/lib/a.cjs 'module.exports = 1;'
put realtime/server.cjs 'require("./lib/a.cjs"); require("fake-dep"); require("node:fs");'
put realtime/tests/a.test.cjs 'test 1'
put node_modules/fake-dep/package.json '{"name":"fake-dep","version":"1.0.0"}'
put node_modules/fake-dep/index.js 'module.exports = 1;'
put resources/data/bad_words.json '["a"]'
check "realtime: first deploy succeeds" rt deploy --ref=main
RT1="$(rt_active)"
check "realtime: no previous release restarts the realtime unit" restarted app-game.service
check "realtime: no previous release is logged as the reason" said "app-game.service will restart, it is not active"
check "realtime: the unit runs from the first release" test "$(game_release)" = "$RT1"

sleep 1
put VERSION php-only
check "realtime: deploy without realtime changes succeeds" rt deploy --ref=main
check "realtime: unchanged realtime code keeps the unit running" kept app-game.service
check "realtime: unchanged realtime deploy still restarts the queue" restarted app-queue.service
check "realtime: unchanged realtime deploy still restarts reverb" restarted app-reverb.service
check "realtime: the skip is logged" said "app-game.service skipped, realtime code and shared/.env unchanged (runs from releases/$RT1)"
check "realtime: the unit stays on the first release" test "$(game_release)" = "$RT1"

sleep 1
put realtime/lib/a.cjs 'module.exports = 2;'
check "realtime: deploy with a changed realtime file succeeds" rt deploy --ref=main
RT3="$(rt_active)"
check "realtime: a changed required file restarts the unit" restarted app-game.service
check "realtime: the change is logged" said "app-game.service will restart, realtime code changed from releases/$RT1"
check "realtime: the unit moved to the new release" test "$(game_release)" = "$RT3"

sleep 1
put node_modules/fake-dep/index.js 'module.exports = 2;'
check "realtime: deploy with a changed dependency succeeds" rt deploy --ref=main
RT4="$(rt_active)"
check "realtime: a changed required package restarts the unit" restarted app-game.service

sleep 1
put resources/data/bad_words.json '["b"]'
check "realtime: deploy with a changed data file succeeds" rt deploy --ref=main
check "realtime: a changed file the server reads restarts the unit" restarted app-game.service

check "realtime: rollback succeeds" rt rollback
check "realtime: rollback is to the previous release" test "$(rt_active)" = "$RT4"
check "realtime: rollback to different realtime code restarts the unit" restarted app-game.service
check "realtime: the unit runs from the rollback target" test "$(game_release)" = "$RT4"

sleep 1
check "realtime: deploy back to main succeeds" rt deploy --ref=main
RT6="$(rt_active)"
for n in 7 8 9; do
    sleep 1
    put VERSION "php-only-$n"
    rt deploy --ref=main
done
check "realtime: the unit still runs from the last restarted release" test "$(game_release)" = "$RT6"
check "realtime: prune keeps the release a realtime unit runs from" test -d "$RT_BASE/releases/$RT6"
check "realtime: the kept release is logged" said "keeping releases/$RT6, a realtime unit still runs from it"

sleep 1
put VERSION php-only-10
touch "$STATE/inactive.app-game.service"
check "realtime: deploy with an inactive realtime unit succeeds" rt deploy --ref=main
check "realtime: an inactive unit is restarted even when unchanged" restarted app-game.service

sleep 1
put VERSION php-only-11
echo '{' > "$RT_BASE/releases/$(game_release)/node_modules/fake-dep/package.json"
check "realtime: deploy from an unreadable running release succeeds" rt deploy --ref=main
check "realtime: an unreadable running release restarts the unit" restarted app-game.service
check "realtime: the missing fingerprint is logged" said "app-game.service will restart, no realtime fingerprint for releases/"

sleep 1
put VERSION php-only-12
touch "$RT_BASE/shared/.env"
check "realtime: deploy after touching shared/.env succeeds" rt deploy --ref=main
check "realtime: an unchanged shared/.env keeps the unit running" kept app-game.service

sleep 1
put VERSION php-only-13
echo "GAME_ONLINE_TOKEN_SECRET=rotated" >> "$RT_BASE/shared/.env"
check "realtime: deploy after changing shared/.env succeeds" rt deploy --ref=main
check "realtime: a changed shared/.env restarts the unit" restarted app-game.service
check "realtime: the shared/.env change is logged" said "app-game.service will restart, shared/.env changed since it started"

sleep 1
put VERSION php-only-14
rm "$FAKE_BIN/a/node"
cp "$(command -v bash)" "$FAKE_BIN/a/node"
check "realtime: deploy after replacing the binary succeeds" rt deploy --ref=main
check "realtime: a replaced executable restarts the unit" restarted app-game.service
check "realtime: the replaced executable is logged" said "app-game.service will restart, its executable was replaced or is unreadable"

sleep 1
put VERSION php-only-14b
ln -sfn b/node "$FAKE_BIN/node"
check "realtime: deploy after repointing the ExecStart symlink succeeds" rt deploy --ref=main
check "realtime: a repointed ExecStart binary restarts the unit" restarted app-game.service
check "realtime: the repointed binary is logged" said "app-game.service will restart, its ExecStart binary resolves to $FAKE_BIN/b/node, not the running $FAKE_BIN/a/node"

sleep 1
put VERSION php-only-14c
echo "ExecStart=$FAKE_BIN/node realtime/server.cjs
Environment=TZ=Asia/Tashkent" > "$STATE/unit.app-game.service"
touch "$STATE/reload.app-game.service"
check "realtime: deploy after a unit file edit succeeds" rt deploy --ref=main
check "realtime: an edited unit definition restarts the unit" restarted app-game.service
check "realtime: the edited unit definition is logged" said "app-game.service will restart, its unit definition changed since it started"
check "realtime: a pending daemon-reload is warned about" said "WARNING realtime: app-game.service has NeedDaemonReload=yes"
check "realtime: a restart before daemon-reload is not recorded as the edited definition" said "WARNING realtime: app-game.service was restarted on its loaded definition, not the edited file on disk"

sleep 1
put VERSION php-only-14c2
check "realtime: deploy before daemon-reload succeeds" rt deploy --ref=main
check "realtime: a definition still pending daemon-reload restarts the unit" restarted app-game.service
rm -f "$STATE/reload.app-game.service"

sleep 1
put VERSION php-only-14d
check "realtime: deploy after daemon-reload succeeds" rt deploy --ref=main
check "realtime: the first deploy after daemon-reload restarts the unit onto the edited definition" restarted app-game.service
check "realtime: the reloaded definition is logged" said "app-game.service will restart, its unit definition changed since it started"

sleep 1
put VERSION php-only-14d2
check "realtime: deploy after the reloaded definition is recorded succeeds" rt deploy --ref=main
check "realtime: a recorded unit definition keeps the unit running" kept app-game.service

sleep 1
put VERSION php-only-14e
echo app-game.service > "$STATE/chdir-on-cache"
check "realtime: deploy while the recorded process moves into the new release succeeds" rt deploy --ref=main
check "realtime: a recorded MainPID that moved into the new release is restarted" restarted app-game.service
check "realtime: the moved working directory is logged" said "app-game.service will restart, its working directory is not the recorded releases/"

if [ "$(id -u)" = 0 ]; then
    sleep 1
    put VERSION php-only-14f
    chown 65534 "$RT_BASE/.realtime-units"
    check "realtime: deploy with a state file owned by another user succeeds" rt deploy --ref=main
    check "realtime: a state file owned by another user is not trusted" restarted app-game.service
    check "realtime: the rewritten state file is owned by the deploying user" test "$(stat -c %u "$RT_BASE/.realtime-units")" = 0
else
    echo "skip realtime: state file owner cases need root to chown"
fi

sleep 1
put VERSION php-only-15
systemctl restart app-game.service
check "realtime: deploy after a restart outside release.sh succeeds" rt deploy --ref=main
check "realtime: a MainPID release.sh did not start restarts the unit" restarted app-game.service
check "realtime: the unrecorded MainPID is logged" said "app-game.service will restart, MainPID "
check "realtime: the unrecorded MainPID names the recorded one" said " is not the recorded "

sleep 1
put VERSION php-only-16
chmod 0666 "$RT_BASE/.realtime-units"
check "realtime: deploy with a writable state file succeeds" rt deploy --ref=main
check "realtime: a group- or world-writable state file is not trusted" restarted app-game.service
check "realtime: the rewritten state file is not world-writable" test "$(stat -c %a "$RT_BASE/.realtime-units")" = 644

sleep 1
put VERSION php-only-17
echo "$WORK" > "$STATE/cwd.app-game.service"
systemctl restart app-game.service
awk -v pid="$(cat "$STATE/pid.app-game.service")" '{ $2 = pid; print }' "$RT_BASE/.realtime-units" > "$WORK/units.next"
cat "$WORK/units.next" > "$RT_BASE/.realtime-units"
check "realtime: deploy with a cwd outside releases succeeds" rt deploy --ref=main
check "realtime: a cwd outside releases restarts the unit" restarted app-game.service
check "realtime: the foreign cwd is logged" said "app-game.service will restart, its working directory is not the recorded releases/"

sleep 1
put VERSION php-only-18
echo app-game.service > "$STATE/crash-with.app-queue.service"
RT_PREV="$(rt_active)"
rt deploy --ref=main
check "realtime: a unit that dies during the deploy fails it" test $? -ne 0
check "realtime: the dead unit fails the smoke check" said "smoke FAILED: app-game.service is not active"
check "realtime: the failed deploy returns to the previous release" test "$(rt_active)" = "$RT_PREV"
check "realtime: auto-rollback restarts the unchanged unit that died" restarted app-game.service
check "realtime: the dead unit is logged on the rollback" test "$(grep -c "app-game.service will restart, it is not active" "$STATE/rt.out")" = 1

sleep 1
put VERSION php-only-19
rm -f "$RT_BASE/.realtime-units"
mkdir "$RT_BASE/.realtime-units"
touch "$STATE/inactive.app-game.service"
check "realtime: deploy with an unwritable state file succeeds" rt deploy --ref=main
check "realtime: an unwritable state file is reported" said "WARNING realtime: cannot write $RT_BASE/.realtime-units; app-game.service is not recorded and the next deploy restarts it"
check "realtime: an unwritable state file is not filled through a directory" test -z "$(ls -A "$RT_BASE/.realtime-units")"
rmdir "$RT_BASE/.realtime-units"
sleep 1
put VERSION php-only-20
check "realtime: deploy after a lost state write succeeds" rt deploy --ref=main
check "realtime: a lost state write restarts the unit" restarted app-game.service
check "realtime: a lost state write names the missing record" said "app-game.service will restart, it has no restart record in $RT_BASE/.realtime-units"

sleep 1
put VERSION php-only-21
touch "$STATE/inactive.app-game.service" "$STATE/mktemp-fail"
check "realtime: deploy when the state temp file cannot be created succeeds" rt deploy --ref=main
rm -f "$STATE/mktemp-fail"
check "realtime: a failed state temp file is reported" said "WARNING realtime: cannot create a temporary file beside $RT_BASE/.realtime-units; app-game.service is not recorded and the next deploy restarts it"

sleep 1
put VERSION php-only-22
touch "$STATE/inactive.app-game.service" "$STATE/no-pid.app-game.service"
check "realtime: deploy when the restarted unit has no MainPID succeeds" rt deploy --ref=main
check "realtime: nothing to record is reported" said "WARNING realtime: app-game.service has no MainPID, release, readable shared/.env or unit definition to record; the next deploy restarts it"
check "realtime: nothing to record leaves no record" test -z "$(grep app-game.service "$RT_BASE/.realtime-units")"
sleep 1
put VERSION php-only-23
check "realtime: deploy after nothing was recorded succeeds" rt deploy --ref=main
check "realtime: a unit with no MainPID is restarted" restarted app-game.service

cat > "$WORK/bad-realtime.conf" <<CONF
APP_BASE="$RT_BASE"
APP_USER="$(id -un)"
SOURCE_OWNER=""
UNITS="app-queue.service"
REALTIME_UNITS="app-game.service"
CONF
chmod 0644 "$WORK/bad-realtime.conf"
bash "$SCRIPT" --config="$WORK/bad-realtime.conf" status > "$STATE/rt.out" 2>&1
check "realtime: a REALTIME_UNITS unit outside UNITS is refused" test $? -ne 0
check "realtime: the refusal names the unit" said "REALTIME_UNITS names app-game.service, which is not in UNITS"

rt_config 30
printf '2\n1\n0\n' > "$STATE/rooms"
: > "$STATE/health.log"
sleep 1
put realtime/lib/a.cjs 'module.exports = 3;'
check "realtime: deploy with live rooms succeeds" rt deploy --ref=main
check "realtime: live rooms are polled until they drain" test "$(wc -l < "$STATE/health.log")" = 3
check "realtime: the live rooms are logged" said "waiting up to 30s for live rooms: app-game.service=2"
check "realtime: the drain is logged" said "realtime: drained, no live rooms after"
check "realtime: the unit restarts after the drain" restarted app-game.service
check "realtime: the drain finishes before migrations run" test "$(line_of "realtime: drained")" -lt "$(line_of "no pending migrations")"
check "realtime: an interrupted drain is said to discard the release" said "interrupting the drain discards the unactivated release"

rt_config 1
printf '4\n' > "$STATE/rooms"
sleep 1
put realtime/lib/a.cjs 'module.exports = 4;'
check "realtime: deploy with rooms that never drain succeeds" rt deploy --ref=main
check "realtime: the drain timeout names the dropped rooms" said "the restart drops live rooms: app-game.service=4"
check "realtime: the unit restarts after the drain times out" restarted app-game.service

rt_config 30
sleep 1
put realtime/lib/a.cjs 'module.exports = 5;'
check "realtime: --no-drain deploy succeeds" rt deploy --ref=main --no-drain
check "realtime: --no-drain is logged" said "realtime: drain skipped (--no-drain)"
check "realtime: --no-drain restarts the unit" restarted app-game.service

rm -f "$STATE/rooms"
sleep 1
put realtime/lib/a.cjs 'module.exports = 6;'
check "realtime: deploy against a server without a room count succeeds" rt deploy --ref=main
check "realtime: a missing room count is logged" said "app-game.service reports no room count; restarting it without a drain"
check "realtime: a missing room count still restarts the unit" restarted app-game.service

sleep 1
RT_PREV="$(rt_active)"
put realtime/lib/a.cjs 'module.exports = 7;'
touch "$STATE/smoke-fail"
rt deploy --ref=main
check "realtime: failed smoke after a realtime change exits non-zero" test $? -ne 0
rm -f "$STATE/smoke-fail"
check "realtime: failed smoke returns current to the previous release" test "$(rt_active)" = "$RT_PREV"
check "realtime: failed smoke puts the unit back on the previous release" test "$(game_release)" = "$RT_PREV"

rt_config 30
printf '1\n0\n' > "$STATE/rooms"
: > "$STATE/health.log"
check "realtime: rollback with live rooms succeeds" rt rollback
check "realtime: rollback polls live rooms until they drain" test "$(wc -l < "$STATE/health.log")" = 2
check "realtime: rollback logs the drain" said "realtime: drained, no live rooms after"
check "realtime: rollback drains before current moves" test "$(line_of "realtime: drained")" -lt "$(line_of "current -> releases/")"
check "realtime: rollback restarts the drained unit" restarted app-game.service
rm -f "$STATE/rooms"

# The realtime nginx guard is rendered per host from shared/.env, so it sits on
# the deploy path and on both rollback paths. What is covered here is release.sh's
# wiring — which installer it runs, the arguments it passes and what it does when
# the step fails; the renderer's own behaviour is
# scripts/install-realtime-nginx.test.sh. The commit and the tree beside the script
# therefore carry stub installers that record their name and arguments.
GUARD_TARGET="$WORK/guard/realtime.conf"
GUARD_LOG="$STATE/guard.log"
mkdir -p "$(dirname "$GUARD_TARGET")"
guard_config() {
    rt_config 0
    cat >> "$RT_CONFIG" <<CONF
REALTIME_NGINX_TARGET="$GUARD_TARGET"
REALTIME_NGINX_TEST="true"
REALTIME_NGINX_RELOAD="true"
CONF
    chmod 0644 "$RT_CONFIG"
}
guard_stub() {
    printf '%s\n' "#!/usr/bin/env bash
# takes --read-as=
printf '%s\\n' \"$1 \$*\" >> \"$GUARD_LOG\"
for arg in \"\$@\"; do
    case \"\$arg\" in
        --target=*) printf 'rendered\\n' > \"\${arg#--target=}\" ;;
    esac
done
[ ! -f \"$STATE/guard-fail\" ] || exit 1
exit 0"
}
ran_only() { test "$(cut -d' ' -f1 "$GUARD_LOG" | sort -u)" = "$1"; }
OWN="$WORK/own"
OWN_INSTALLER="$OWN/scripts/install-realtime-nginx.sh"
mkdir -p "$OWN/deploy/nginx" "$OWN/scripts"
cp deploy/release.sh "$OWN/deploy/release.sh"
guard_stub beside > "$OWN_INSTALLER"
touch "$OWN/scripts/verify-realtime-guard.sh" "$OWN/deploy/nginx/realtime.conf.template"
chmod -R go-w "$OWN"
SCRIPT="$OWN/deploy/release.sh"

guard_config
sleep 1
put VERSION guard-absent
GUARD_PREV="$(rt_active)"
: > "$GUARD_LOG"
rt deploy --ref=main
check "guard: a commit without the installer fails the deploy" test $? -ne 0
check "guard: that commit is refused before activation" test "$(rt_active)" = "$GUARD_PREV"
check "guard: that refusal names the missing installer" said "no scripts/install-realtime-nginx.sh in this release; realtime nginx guard left as installed"

sleep 1
put scripts/install-realtime-nginx.sh "$(guard_stub commit)"
: > "$GUARD_LOG"
check "guard: deploy runs the renderer" rt deploy --ref=main
check "guard: a deploy runs the installer of its commit" ran_only commit
check "guard: it is given the shared .env" grep -q -- "--env=$RT_BASE/shared/.env" "$GUARD_LOG"
check "guard: it is given the configured target" grep -q -- "--target=$GUARD_TARGET" "$GUARD_LOG"
check "guard: it is given the config's PHP" grep -q -- "--php=php" "$GUARD_LOG"
check "guard: it is given the release to read shared/.env with" grep -q -- "--app-root=$RT_BASE/releases/$(rt_active) " "$GUARD_LOG"
check "guard: it is given the user to read shared/.env as" grep -q -- "--read-as=$(id -un) " "$GUARD_LOG"
check "guard: it is given the configured test and reload commands" grep -q -- "--test=true" "$GUARD_LOG"
check "guard: the target was written" test -f "$GUARD_TARGET"
check "guard: the installer's copy is removed" test -z "$(find "$RT_BASE" -maxdepth 1 -name '.work.*')"

sleep 1
put VERSION guard-build-output
echo untouched > "$STATE/outside"
cat > "$STATE/build-extra" <<EXTRA
printf 'touch "%s"\n' "$STATE/built-installer-ran" > scripts/install-realtime-nginx.sh
ln -s "$STATE/outside" .release
EXTRA
: > "$GUARD_LOG"
check "pristine: deploy of a build that rewrites the installer succeeds" rt deploy --ref=main
rm -f "$STATE/build-extra"
check "pristine: the release holds the rewritten installer" grep -q built-installer-ran "$RT_BASE/current/scripts/install-realtime-nginx.sh"
check "pristine: the rewritten installer did not run" test ! -e "$STATE/built-installer-ran"
check "pristine: the commit's installer ran" ran_only commit
check "marker: a link in place of .release is replaced" test -f "$RT_BASE/current/.release" -a ! -L "$RT_BASE/current/.release"
check "marker: .release names the release" grep -qx "id=$(rt_active)" "$RT_BASE/current/.release"
check "marker: the file the link named is unchanged" test "$(cat "$STATE/outside")" = untouched
: > "$GUARD_LOG"
check "pristine: rollback succeeds" rt rollback
check "pristine: move forward to that release succeeds" rt rollback "$(find "$RT_BASE/releases" -mindepth 1 -maxdepth 1 -type d -printf '%f\n' | sort | tail -1)"
check "pristine: a rollback to it does not run the rewritten installer" test ! -e "$STATE/built-installer-ran"
check "pristine: a rollback runs the installer beside the script" ran_only beside

sleep 1
GUARD_PREV="$(rt_active)"
put VERSION guard-fail
touch "$STATE/guard-fail"
: > "$STATE/units.log"
rt deploy --ref=main
check "guard: a failing renderer fails the deploy" test $? -ne 0
rm -f "$STATE/guard-fail"
# The guard runs before the symlink moves, so a failure is a refusal rather than a
# rollback: current never left the previous release and nothing was reloaded.
check "guard: a failing renderer leaves current where it was" test "$(rt_active)" = "$GUARD_PREV"
check "guard: the failure names the step and says it was before activation" said "failed its realtime nginx guard before activation"
check "guard: the failure names the file to install" said "install deploy/nginx/dynamic-limit-zone.conf and retry"
check "guard: a refused deploy reloads nothing" kept app-queue.service
check "guard: the refusal is recorded as not activated" grep -q "deploy-failed realtime-nginx-preflight not-activated current:$GUARD_PREV\$" "$RT_BASE/release.log"
check "guard: a refused deploy is not recorded as rolled back" test "$(grep -cE "rolled-back-to:$GUARD_PREV realtime-nginx-failed|$GUARD_PREV rollback-from:[0-9a-f-]+ realtime-nginx-failed" "$RT_BASE/release.log")" = 0

# The installed snippet does not depend on the release, so a rollback must finish
# whatever installer the target carries: dying here leaves `current` already moved
# with nothing reloaded.
sleep 1
put scripts/install-realtime-nginx.sh "#!/usr/bin/env bash
echo older >> \"$GUARD_LOG\"
for arg in \"\$@\"; do
    case \"\$arg\" in
        --env=*|--target=*|--php=*|--test=*|--reload=*) ;;
        *) echo usage; exit 1 ;;
    esac
done"
: > "$GUARD_LOG"
check "older: deploy of a commit whose installer lacks the reader options succeeds" rt deploy --ref=main
GUARD_OLD="$(rt_active)"
check "older: the installer beside the script ran instead" ran_only beside
check "older: the choice is logged" said "this release's realtime nginx installer predates --read-as; using the one beside this script"
sleep 1
put scripts/install-realtime-nginx.sh "$(guard_stub commit)"
check "older: a newer deploy succeeds" rt deploy --ref=main
GUARD_NEW="$(rt_active)"
: > "$GUARD_LOG"
check "older: rollback to it succeeds" rt rollback "$GUARD_OLD"
check "older: that rollback moved current" test "$(rt_active)" = "$GUARD_OLD"
check "older: that rollback ran the installer beside the script" ran_only beside
check "older: that rollback read shared/.env with the target release" grep -q -- "--app-root=$RT_BASE/releases/$GUARD_OLD " "$GUARD_LOG"
check "older: that rollback is recorded clean" grep -q " $GUARD_OLD rollback-from:$GUARD_NEW\$" "$RT_BASE/release.log"
sleep 1
put VERSION guard-auto-rollback
echo "$RT_BASE $GUARD_OLD" > "$STATE/smoke-healthy-only"
: > "$GUARD_LOG"
rt deploy --ref=main
check "older: an unhealthy deploy on top of it fails" test $? -ne 0
rm -f "$STATE/smoke-healthy-only"
check "older: the automatic rollback returns to it" test "$(rt_active)" = "$GUARD_OLD"
check "older: the automatic rollback ran the installer beside the script" test "$(cut -d' ' -f1 "$GUARD_LOG" | paste -sd' ' -)" = "commit beside"
check "older: the automatic rollback is not recorded as unhealthy" test -z "$(grep "$GUARD_OLD rollback-from:.* realtime-nginx-failed" "$RT_BASE/release.log")"

check "back: move forward again" rt rollback "$GUARD_NEW"
rm -f "$RT_BASE/releases/$GUARD_OLD/scripts/install-realtime-nginx.sh"
: > "$GUARD_LOG"
check "guard: rollback to a release without the installer succeeds" rt rollback "$GUARD_OLD"
check "guard: that rollback moved current" test "$(rt_active)" = "$GUARD_OLD"
check "guard: that rollback renders with the installer beside the script" ran_only beside
check "guard: that rollback reloaded the runtime" restarted app-queue.service

touch "$STATE/guard-fail"
check "back: a rollback whose renderer fails still succeeds" rt rollback "$GUARD_NEW"
rm -f "$STATE/guard-fail"
check "back: it moved current" test "$(rt_active)" = "$GUARD_NEW"
check "back: it reloaded the runtime" restarted app-queue.service
check "back: it warns about the renderer" said "WARNING realtime nginx guard after rollback FAILED"
check "back: it records the renderer's failure" grep -q " $GUARD_NEW rollback-from:$GUARD_OLD realtime-nginx-failed\$" "$RT_BASE/release.log"

chmod g+w "$OWN_INSTALLER"
: > "$GUARD_LOG"
check "back: a rollback succeeds when the installer beside the script is group-writable" rt rollback "$GUARD_OLD"
check "back: that installer does not run" test ! -s "$GUARD_LOG"
check "back: the skip says what is wrong" said "no usable realtime nginx installer beside this script"
check "back: the skip still reloads the runtime" restarted app-queue.service
chmod g-w "$OWN_INSTALLER"
mv "$OWN_INSTALLER" "$OWN_INSTALLER.real"
ln -s install-realtime-nginx.sh.real "$OWN_INSTALLER"
check "back: a rollback succeeds when the installer beside the script is a link" rt rollback "$GUARD_NEW"
check "back: a linked installer does not run" test ! -s "$GUARD_LOG"
rm -f "$OWN_INSTALLER"
mv "$OWN_INSTALLER.real" "$OWN_INSTALLER"

INSIDE="$RT_BASE/releases/$GUARD_NEW"
mkdir -p "$INSIDE/deploy/nginx"
cp "$OWN/deploy/release.sh" "$INSIDE/deploy/release.sh"
cp "$OWN_INSTALLER" "$OWN/scripts/verify-realtime-guard.sh" "$INSIDE/scripts/"
cp "$OWN/deploy/nginx/realtime.conf.template" "$INSIDE/deploy/nginx/"
chmod -R go-w "$INSIDE/deploy" "$INSIDE/scripts"
SCRIPT="$INSIDE/deploy/release.sh"
check "back: a rollback by the copy inside a release succeeds" rt rollback "$GUARD_OLD"
check "back: an installer inside releases/ does not run" test ! -s "$GUARD_LOG"
SCRIPT="$OWN/deploy/release.sh"

sleep 1
SHA_G="$(commit guard-artifact)"
rm -rf "$WORK/art" && mkdir -p "$WORK/art/vendor" "$WORK/art/public/build"
git -C "$REMOTE" archive HEAD | tar -x -C "$WORK/art"
touch "$WORK/art/vendor/autoload.php" && echo '{}' > "$WORK/art/public/build/manifest.json"
printf 'touch "%s"\n' "$STATE/built-installer-ran" > "$WORK/art/scripts/install-realtime-nginx.sh"
: > "$GUARD_LOG"
check "mirror: an artifact whose commit repo.git lacks deploys" rt deploy --artifact="$(artifact guard "$SHA_G\n" "$SHA_G")"
check "mirror: the fetch is logged" said "commit ${SHA_G:0:7} is not in $RT_BASE/repo.git; fetching it from GIT_REMOTE"
check "mirror: the commit's installer ran" ran_only commit
check "mirror: the artifact's installer did not" test ! -e "$STATE/built-installer-ran"
sleep 1
check "mirror: the same artifact deploys again" rt deploy --artifact="$WORK/art-guard/release-${SHA_G:0:7}.tar.gz"
check "mirror: a commit repo.git has is not fetched" test -z "$(grep "fetching it" "$STATE/rt.out")"
GUARD_PREV="$(rt_active)"
BEFORE="$(releases_in "$RT_BASE")"
rt deploy --artifact="$(artifact unknown "0123456789012345678901234567890123456789\n" 0123456789)"
check "mirror: a commit GIT_REMOTE lacks is refused" test $? -ne 0
check "mirror: the refusal names the commit and repo.git" said "release: commit 0123456 is not in $RT_BASE/repo.git even after a fetch from GIT_REMOTE"
check "mirror: the refusal leaves current alone" test "$(rt_active)" = "$GUARD_PREV"
check "mirror: the refusal leaves no release" test "$(releases_in "$RT_BASE")" = "$BEFORE"
sed -i "s|^GIT_REMOTE=.*|GIT_REMOTE=\"$WORK/no-remote\"|" "$RT_CONFIG"
rt deploy --artifact="$WORK/art-unknown/release-0123456.tar.gz"
check "mirror: an unreachable GIT_REMOTE is refused" test $? -ne 0
check "mirror: that refusal names the fetch" said "release: cannot fetch GIT_REMOTE into $RT_BASE/repo.git"

chmod 0711 "$WORK"
if [ "$(id -u)" != 0 ]; then
    echo "skip two users: the cases with an APP_USER other than the deploying one need root"
elif ! runuser -u nobody -- test -x "$WORK" 2>/dev/null; then
    echo "skip two users: nobody cannot enter $WORK; run the suite with a TMPDIR every user can enter"
else
    TU_BASE="$WORK/tu"
    TU_CONFIG="$WORK/two-users.conf"
    TU_STATE="$WORK/tu-state"
    TU_GROUP="$(id -gn nobody)"
    mkdir -p "$TU_BASE/shared/storage/app/public" "$TU_STATE" "$WORK/tu-stubs" "$WORK/tu-target" "$WORK/outside/cache"
    echo "APP_ENV=testing" > "$TU_BASE/shared/.env"
    echo 0 > "$TU_STATE/pending"
    touch "$TU_STATE/chmod.log" "$TU_STATE/node.log" "$TU_STATE/reader.log"
    chmod -R a+rwX "$TU_STATE"
    chmod 0711 "$STUBS" "$FAKE_BIN"
    cat > "$WORK/tu-stubs/chown" <<STUB
#!/usr/bin/env bash
echo "\$(stat -c %u "\${!#}/artisan" 2>/dev/null || echo -) \$*" >> "$WORK/chown.log"
exec "$(command -v chown)" "\$@"
STUB
    for tool in chmod node; do
        cat > "$WORK/tu-stubs/$tool" <<STUB
#!/usr/bin/env bash
echo "\$(id -un)" >> "$TU_STATE/$tool.log"
exec "$(command -v "$tool")" "\$@"
STUB
    done
    chmod +x "$WORK/tu-stubs"/*
    tu_config() {
        cat > "$TU_CONFIG" <<CONF
APP_BASE="$TU_BASE"
APP_USER="nobody"
APP_GROUP="$TU_GROUP"
SOURCE_OWNER="$1"
PHP_BIN="$STUBS/php"
BUILD_CACHE="$WORK/tu-cache"
GIT_REMOTE="$REMOTE"
UNITS="app-game.service"
REALTIME_UNITS="app-game.service"
SMOKE_URLS=""
KEEP_RELEASES=10
REALTIME_NGINX_TARGET="$WORK/tu-target/realtime.conf"
REALTIME_NGINX_TEST="true"
REALTIME_NGINX_RELOAD="true"
CONF
        chmod 0644 "$TU_CONFIG"
    }
    tu() {
        sleep 1
        : > "$WORK/chown.log"
        RUN_BASE="$TU_BASE" STATE="$TU_STATE" PATH="$WORK/tu-stubs:$PATH" \
            bash "$SCRIPT" --config="$TU_CONFIG" "$@" > "$STATE/rt.out" 2>&1
    }
    owner() { stat -c %U "$TU_BASE/current/$1"; }
    for file in scripts/install-realtime-nginx.sh scripts/verify-realtime-guard.sh deploy/nginx/realtime.conf.template; do
        mkdir -p "$(dirname "$REMOTE/$file")"
        cp "$file" "$REMOTE/$file"
        cp "$file" "$OWN/$file"
    done
    chmod -R go-w "$OWN"
    SHA_T="$(commit two-users)"
    echo untouched > "$WORK/outside/file"
    cat > "$TU_STATE/build-extra" <<EXTRA
id -un > "$TU_STATE/builder"
printf 'touch "%s"\n' "$TU_STATE/built-installer-ran" > scripts/install-realtime-nginx.sh
ln -s "$WORK/outside/file" .release
EXTRA
    tu_config root
    check "two users: deploy with a build succeeds" tu deploy --ref=main
    TU_FIRST="$(basename "$(readlink "$TU_BASE/current")")"
    check "two users: APP_USER built the release" test "$(cat "$TU_STATE/builder")" = nobody
    check "two users: only APP_USER read shared/.env with the release" test "$(sort -u "$TU_STATE/reader.log")" = nobody
    check "two users: the guard is rendered from the commit's template" grep -qF "location = /app/fixturekey0000001 {" "$WORK/tu-target/realtime.conf"
    check "two users: the rewritten installer did not run" test ! -e "$TU_STATE/built-installer-ran"
    check "two users: a link in place of .release is not followed" test "$(cat "$WORK/outside/file")" = untouched
    check "two users: .release belongs to SOURCE_OWNER" test "$(owner .release)" = root
    check "two users: the source belongs to SOURCE_OWNER" test "$(owner artisan)" = root
    check "two users: bootstrap/cache belongs to APP_USER" test "$(owner bootstrap/cache)" = nobody
    check "two users: APP_USER set the mode of the cached files" grep -qx nobody "$TU_STATE/chmod.log"
    check "two users: the cached config is not world-readable" test "$(stat -c '%U %a' "$TU_BASE/current/bootstrap/cache/config.php")" = "nobody 640"

    rm -f "$TU_STATE/build-extra"
    : > "$TU_STATE/node.log"
    check "two users: a second deploy succeeds" tu deploy --ref=main
    check "two users: the realtime code is compared as APP_USER" said "app-game.service skipped, realtime code and shared/.env unchanged (runs from releases/$TU_FIRST)"
    check "two users: only APP_USER read the realtime code" test "$(sort -u "$TU_STATE/node.log")" = nobody

    : > "$TU_STATE/reader.log"
    check "two users: rollback succeeds" tu rollback "$TU_FIRST"
    check "two users: a rollback reads shared/.env as APP_USER" test "$(sort -u "$TU_STATE/reader.log")" = nobody
    check "two users: a rollback does not run the release's installer" test ! -e "$TU_STATE/built-installer-ran"

    TU_ACTIVE="$(readlink "$TU_BASE/current")"
    cat > "$TU_STATE/build-extra" <<EXTRA
rm -rf bootstrap && ln -s "$WORK/outside" bootstrap
EXTRA
    tu deploy --ref=main
    check "two users: a link in place of bootstrap refuses the deploy" test $? -ne 0
    check "two users: that refusal names bootstrap/cache" said "is not a directory of the release; it was not activated"
    check "two users: the directory the link named keeps its owner" test "$(stat -c %U "$WORK/outside/cache")" = root
    check "two users: that refusal leaves current alone" test "$(readlink "$TU_BASE/current")" = "$TU_ACTIVE"
    rm -f "$TU_STATE/build-extra"

    rm -rf "$WORK/art" && mkdir -p "$WORK/art/vendor" "$WORK/art/public/build"
    git -C "$REMOTE" archive HEAD | tar -x -C "$WORK/art"
    touch "$WORK/art/vendor/autoload.php" && echo '{}' > "$WORK/art/public/build/manifest.json"
    echo "$SHA_T" > "$WORK/art/RELEASE_COMMIT"
    TU_ART="$WORK/release-${SHA_T:0:7}.tar.gz"
    tar -czf "$TU_ART" --owner=65533 --group=65533 --numeric-owner -C "$WORK/art" .
    check "two users: artifact deploy succeeds" tu deploy --artifact="$TU_ART"
    check "two users: the artifact's own user ids are not applied" test "$(grep "/releases/" "$WORK/chown.log" | head -1 | cut -d' ' -f1)" = 0
    check "two users: an artifact's source never belongs to APP_USER" test -z "$(grep -E "nobody:$TU_GROUP .*/releases/[^/]+\$" "$WORK/chown.log")"
    check "two users: an artifact's bootstrap/cache belongs to APP_USER" test "$(owner bootstrap/cache)" = nobody

    tu_config ""
    check "two users: artifact deploy without a SOURCE_OWNER succeeds" tu deploy --artifact="$TU_ART"
    check "two users: without a SOURCE_OWNER bootstrap/cache belongs to APP_USER" test "$(owner bootstrap/cache)" = nobody
    check "two users: without a SOURCE_OWNER the source belongs to APP_USER" test "$(owner artisan)" = nobody
fi

if [ "$fail" -ne 0 ]; then
    echo "release.test.sh: FAILED"
    exit 1
fi
echo "release.test.sh: all cases passed"
