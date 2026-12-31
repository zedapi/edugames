#!/usr/bin/env bash
# Cases for scripts/verify-runtime-config.sh. The checkout is a
# fixture and php and redis-cli are stubs on PATH, so no case reaches a server.
set -u

cd "$(dirname "$0")/.." || exit 1
REPO="$(pwd)"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/verify-runtime-config-test.XXXXXX")"
trap 'rm -rf "$WORK"' EXIT

fail=0
ok() { printf 'ok   %s\n' "$1"; }
bad() { printf 'FAIL %s\n' "$1"; fail=1; }
check() {
    local name="$1"
    shift
    if "$@"; then ok "$name"; else bad "$name"; fi
}

ROOT="$WORK/checkout"
STUBS="$WORK/stubs"
export STATE="$WORK/state"
mkdir -p "$ROOT/scripts" "$ROOT/deploy/php" "$ROOT/deploy/redis" "$ROOT/bootstrap/cache" "$STUBS" "$STATE" "$WORK/conf.d" "$WORK/pool.d"
cp "$REPO/scripts/verify-runtime-config.sh" "$ROOT/scripts/"
cp "$REPO/deploy/php/opcache.ini" "$ROOT/deploy/php/"
cp "$REPO/deploy/redis/edugames.conf" "$ROOT/deploy/redis/"
touch "$WORK/conf.d/10-opcache.ini"
printf 'pm.max_children = 10\npm.max_requests = 500\nrequest_terminate_timeout = 60s\npm.status_path = /status\n' > "$WORK/pool.d/www.conf"
printf '[global]\nprocess_control_timeout = 3s\n' > "$WORK/php-fpm.conf"
POOL_DIR="$WORK/pool.d"

cat > "$STUBS/php" <<'STUB'
#!/usr/bin/env bash
echo "$PWD" >> "$STATE/cwd.log"
case "$*" in
    *parse_ini_file*) echo "  ok    opcache.enable = 1" ;;
    *database.redis.default*)
        id -un >> "$STATE/boot.log"
        [ ! -f "$STATE/boot-fail" ] || exit 255
        echo "Warning: printed by the interpreter at start"
        cat "$STATE/connection"
        ;;
    *convert_tz*)
        id -un >> "$STATE/boot.log"
        cat "$STATE/zones"
        ;;
    *explicit_defaults_for_timestamp*)
        id -un >> "$STATE/boot.log"
        echo 1
        ;;
esac
STUB
cat > "$STUBS/redis-cli" <<'STUB'
#!/usr/bin/env bash
echo "$*" >> "$STATE/argv.log"
echo "${REDISCLI_AUTH-unset}" >> "$STATE/auth.log"
case "$*" in
    *"-p $(cat "$STATE/good-port") "*) ;;
    *) printf '%s\nwrong-instance\n' "${!#}"; exit 0 ;;
esac
case "${!#}" in
    maxmemory-policy) printf 'maxmemory-policy\nnoeviction\n' ;;
    appendonly) printf 'appendonly\nyes\n' ;;
    maxmemory) printf 'maxmemory\n1073741824\n' ;;
    bind) printf 'bind\n%s\n' "$(cat "$STATE/bind")" ;;
    protected-mode) printf 'protected-mode\n%s\n' "$(cat "$STATE/protected-mode")" ;;
esac
STUB
chmod +x "$STUBS"/*

connection() { printf 'redis.host=%s\nredis.port=%s\nredis.username=%s\nredis.password=%s\n' "$@" > "$STATE/connection"; }
zones() { printf 'driver=mysql\nzone.session=%s\nzone.server=%s\nzone.system=%s\nzone.application=Asia/Tashkent\noffsets.session=%s\noffsets.server=%s\noffsets.application=18000,18000\n' "$@" > "$STATE/zones"; }
zones SYSTEM SYSTEM +05 18000,18000 18000,18000
run() {
    rm -f "$STATE"/*.log
    PHP_FPM_CONF_DIR="$WORK/conf.d" PHP_FPM_POOL_DIR="$POOL_DIR" PATH="$STUBS:$PATH" \
        sh "$ROOT/scripts/verify-runtime-config.sh" "$@" > "$WORK/out" 2>&1
}
says() { grep -qF -- "$1" "$WORK/out"; }

echo 127.0.0.1 > "$STATE/bind"
echo yes > "$STATE/protected-mode"

echo 6379 > "$STATE/good-port"
connection 127.0.0.1 6379 "" ""
check "default port without a password: exit 0" run
check "default port without a password: the default instance is asked" grep -qx -- "-h 127.0.0.1 -p 6379 config get maxmemory-policy" "$STATE/argv.log"
check "default port without a password: no password is offered" test "$(sort -u "$STATE/auth.log")" = unset

echo 6381 > "$STATE/good-port"
connection 127.0.0.2 6381 "" 'fixture pass"word\1'
check "configured instance: exit 0" run
check "configured instance: every question goes to its host and port" test "$(grep -c -- '^-h 127.0.0.2 -p 6381 config get ' "$STATE/argv.log")" = "$(wc -l < "$STATE/argv.log")"
check "configured instance: the report names it" says "asking 127.0.0.2:6381"
check "configured instance: the password reaches redis-cli whole" test "$(sort -u "$STATE/auth.log")" = 'fixture pass"word\1'
check "configured instance: the password is not an argument" test -z "$(grep -F 'fixture' "$STATE/argv.log")"
check "configured instance: the password is not printed" test -z "$(grep -F 'fixture' "$WORK/out")"

connection 127.0.0.1 6381 app-user fixture-password
check "named Redis user: exit 0" run
check "named Redis user: it is passed on" grep -qx -- "-h 127.0.0.1 -p 6381 --user app-user config get appendonly" "$STATE/argv.log"

connection 127.0.0.1 6380 "" ""
run
check "another instance's answers fail the check" test $? -eq 1
check "another instance's policy is reported" says "maxmemory-policy = wrong-instance"

connection 127.0.0.1 6381 "" ""
check "loopback bind: exit 0" run
check "loopback bind: it is reported" says "bind = 127.0.0.1"
echo "127.0.0.1 -::1" > "$STATE/bind"
check "both loopback families: exit 0" run
for bind in "" "*" "0.0.0.0" "127.0.0.1 10.0.0.5" "127.0.0.1 -::*"; do
    printf '%s\n' "$bind" > "$STATE/bind"
    run
    check "bind '$bind': exit 1" test $? -eq 1
    check "bind '$bind': it is reported" says "FAIL  bind = "
done
echo 127.0.0.1 > "$STATE/bind"
echo no > "$STATE/protected-mode"
run
check "protected mode off: exit 1" test $? -eq 1
check "protected mode off: it is reported" says "FAIL  protected-mode = no"
echo yes > "$STATE/protected-mode"
check "the committed Redis file binds loopback only" test "$(sed -n 's/^bind //p' "$REPO/deploy/redis/edugames.conf")" = 127.0.0.1
check "the committed Redis file keeps protected mode on" test "$(sed -n 's/^protected-mode //p' "$REPO/deploy/redis/edugames.conf")" = yes

check "Debian layout, php-fpm.conf above pool.d: exit 0" run
check "Debian layout, php-fpm.conf above pool.d: it is reported" says "ok    process_control_timeout = 3s"
printf '[global]\nprocess_control_timeout = 0\n' > "$WORK/php-fpm.conf"
run
check "Debian layout, reload timeout off: exit 1" test $? -eq 1
check "Debian layout, reload timeout off: the value is named" says "FAIL  process_control_timeout = 0, expected 3s"
rm -f "$WORK/php-fpm.conf"
run
check "no php-fpm.conf: exit 1" test $? -eq 1
check "no php-fpm.conf: it is reported" says "FAIL  process_control_timeout is not set in $WORK/php-fpm.conf"
printf '[global]\nprocess_control_timeout = 3s\n' > "$WORK/php-fpm.conf"

POOL_DIR="$WORK/etc"
mkdir -p "$POOL_DIR"
shared_conf() { { printf '[global]\n%s\n[www]\n' "$1"; cat "$WORK/pool.d/www.conf"; } > "$POOL_DIR/php-fpm.conf"; }
for line in "process_control_timeout = 3s" "process_control_timeout=3" "process_control_timeout = 3s ; reload"; do
    shared_conf "$line"
    check "one shared php-fpm.conf, '$line': exit 0" run
    check "one shared php-fpm.conf, '$line': it is reported" says "ok    process_control_timeout = 3"
done
for line in "" ";process_control_timeout = 3s"; do
    shared_conf "$line"
    run
    check "one shared php-fpm.conf, '$line': exit 1" test $? -eq 1
    check "one shared php-fpm.conf, '$line': it is reported" says "FAIL  process_control_timeout is not set in $WORK/etc/php-fpm.conf"
done
for value in 0 30s 3m; do
    shared_conf "process_control_timeout = $value"
    run
    check "one shared php-fpm.conf, reload timeout $value: exit 1" test $? -eq 1
    check "one shared php-fpm.conf, reload timeout $value: the value is named" says "FAIL  process_control_timeout = $value, expected 3s"
done
POOL_DIR="$WORK/pool.d"

check "one time zone everywhere: exit 0" run
check "one time zone everywhere: all four are reported" says "session SYSTEM, server SYSTEM, system +05, application Asia/Tashkent"
zones +05:00 +05:00 UTC 18000,18000 18000,18000
check "a system zone nothing reads: exit 0" run
zones SYSTEM SYSTEM UTC 0,0 0,0
run
check "server on another offset than the application: exit 1" test $? -eq 1
check "server on another offset than the application: it is reported" says "FAIL  the database clock and the application clock differ"
zones +05:00 SYSTEM UTC 18000,18000 0,0
run
check "sessions that keep the server's zone on another offset: exit 1" test $? -eq 1
zones +00:00 SYSTEM +05 0,0 18000,18000
run
check "an application session on another offset: exit 1" test $? -eq 1
zones Europe/Berlin SYSTEM +05 3600,7200 18000,18000
run
check "a session zone with summer time: exit 1" test $? -eq 1
zones Asia/Tashkent SYSTEM +05 , 18000,18000
run
check "a zone the server cannot convert: exit 1" test $? -eq 1
: > "$STATE/zones"
run
check "unreadable time zones: exit 1" test $? -eq 1
check "unreadable time zones: it is reported" says "could not read the database time zones"
zones SYSTEM SYSTEM +05 18000,18000 18000,18000

touch "$STATE/boot-fail"
run
check "unreadable configuration: exit 1" test $? -eq 1
check "unreadable configuration: it is named" says "could not read the Redis host and port through the application configuration"
check "unreadable configuration: no instance is asked" test ! -e "$STATE/argv.log"
rm -f "$STATE/boot-fail"

booted_in() { [ "$(tail -n +2 "$STATE/cwd.log" | sort -u)" = "$1" ]; }
LIVE="$WORK/live"
mkdir -p "$LIVE/releases/one/bootstrap/cache" "$LIVE/releases/one/vendor"
touch "$LIVE/releases/one/bootstrap/app.php" "$LIVE/releases/one/vendor/autoload.php"
ln -s releases/one "$LIVE/current"
connection 127.0.0.1 6381 "" ""
check "no application directory named: exit 0" run
check "no application directory named: the checkout is booted" booted_in "$ROOT"
check "--app: exit 0" run --app="$LIVE/current"
check "--app: the named directory is booted, not the checkout" booted_in "$LIVE/releases/one"
check "--app: the report names it" says "application: $LIVE/releases/one"
run --app="$WORK/no-such-directory"
check "--app with no application in it: exit 2" test $? -eq 2
run --app=
check "--app without a value: exit 2" test $? -eq 2
run --nope
check "an unknown argument: exit 2" test $? -eq 2

chmod 0711 "$WORK"
if [ "$(id -u)" != 0 ]; then
    echo "skip application user: booting as another user needs root"
elif ! runuser -u nobody -- test -x "$WORK" 2>/dev/null; then
    echo "skip application user: nobody cannot enter $WORK; use a TMPDIR every user can enter"
else
    chmod 1777 "$STATE"
    connection 127.0.0.1 6381 "" ""
    chown nobody "$ROOT/bootstrap/cache"
    check "application user: exit 0" run
    check "application user: root boots the application as the owner of bootstrap/cache" test "$(sort -u "$STATE/boot.log")" = nobody
    chown root "$ROOT/bootstrap/cache"
    chown nobody "$LIVE/releases/one/bootstrap/cache"
    check "--app: exit 0 as root" run --app="$LIVE/current"
    check "--app: root boots it as the owner of its own bootstrap/cache" test "$(sort -u "$STATE/boot.log")" = nobody
fi

if [ "$fail" -ne 0 ]; then
    echo "verify-runtime-config.test.sh: FAILED"
    exit 1
fi
echo "verify-runtime-config.test.sh: all cases passed"
