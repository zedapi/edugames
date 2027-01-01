#!/usr/bin/env sh
# Verify the host runtime settings the application depends on.
#
#   scripts/verify-runtime-config.sh [--app=<application directory>]
#
# THIS SCRIPT ONLY WORKS ON THE ORIGIN HOST: it reads the local PHP ini set, the
# PHP-FPM pool files, the local Redis and the database session. What this
# repository cannot ship as a value is checked as a fact about the host instead:
#
#   * the OPcache directives in deploy/php/opcache.ini, which are host-independent
#     and are compared directive by directive rather than listed again here;
#   * the PHP-FPM pool keys that bound a spike (pm.max_children, pm.max_requests,
#     request_terminate_timeout, pm.status_path) — max_children is derived per host
#     (docs/production-operations.md, "PHP-FPM pool sizing"), so only its presence
#     is checked, while pm.max_requests is pinned at 500 by the runbook;
#   * process_control_timeout in the [global] section of php-fpm.conf, pinned at 3s,
#     because without it a reload cuts the requests that are still open;
#   * the Redis eviction policy and persistence, because the queue shares the
#     instance with the cache and an evicting policy discards queued jobs silently;
#     the instance asked is the one the booted application is configured for;
#   * the Redis bind address and protected mode, because every client is local;
#   * explicit_defaults_for_timestamp on the application's own DB session, because
#     a migration run without it gives a NOT NULL TIMESTAMP an implicit default;
#   * the time zone of that session and of the server, because the realtime servers
#     keep the server's zone and write NOW() into rows PHP reads on app.timezone.
#
# Override the discovered paths with PHP_FPM_CONF_DIR, PHP_FPM_POOL_DIR and
# REDIS_CLI when this host lays them out differently. php-fpm.conf is read from the
# pool directory when it is there, otherwise from the directory above it. Run by
# root, the application boots as the owner of bootstrap/cache; override that with
# APP_USER.
#
# --app names the directory of the application to boot, a live release for example.
# The expected settings still come from the checkout this script is in, so root can
# run a checkout it owns. Without it that checkout is booted too.
#
# Exit 0 = every checked setting holds. Exit 1 = at least one does not.
# Exit 2 = the check could not run at all; that is not a pass.

set -eu

ROOT="$(CDPATH='' cd -- "$(dirname -- "$0")/.." && pwd)"
OPCACHE_INI="$ROOT/deploy/php/opcache.ini"
REDIS_CONF="$ROOT/deploy/redis/edugames.conf"

APP_ROOT="$ROOT"

for ARG in "$@"; do
    case "$ARG" in
        --app=*)
            APP_ROOT="$(CDPATH='' cd -P -- "${ARG#--app=}/" 2>/dev/null && pwd)" || APP_ROOT=""
            if [ ! -f "$APP_ROOT/bootstrap/app.php" ] || [ ! -f "$APP_ROOT/vendor/autoload.php" ]; then
                echo "no application in '${ARG#--app=}'" >&2
                exit 2
            fi
            ;;
        -h|--help)
            echo "usage: $0 [--app=<application directory>]"
            exit 0
            ;;
        *)
            echo "unknown argument: $ARG" >&2
            exit 2
            ;;
    esac
done

FAILURES=0
CHECKED=0

fail() {
    echo "  FAIL  $1"
    FAILURES=$((FAILURES + 1))
}

pass() {
    echo "  ok    $1"
}

count() {
    CHECKED=$((CHECKED + 1))
}

APP_USER="${APP_USER:-$(stat -c '%U' "$APP_ROOT/bootstrap/cache" 2>/dev/null || id -un)}"

as_app() {
    if [ "$(id -u)" != 0 ] || [ "$APP_USER" = "$(id -un)" ]; then
        "$@"
    else
        runuser -u "$APP_USER" -- "$@"
    fi
}

if [ ! -f "$OPCACHE_INI" ] || [ ! -f "$REDIS_CONF" ]; then
    echo "missing $OPCACHE_INI or $REDIS_CONF — run this from a checkout" >&2
    exit 2
fi

if ! command -v php >/dev/null 2>&1; then
    echo "php not on PATH — run this on the origin host" >&2
    exit 2
fi

# ---------------------------------------------------------------- OPcache

echo "application: $APP_ROOT"
echo
echo "OPcache (deploy/php/opcache.ini)"

# PHP itself parses the committed file and compares each directive against its own
# effective value, so a directive added to deploy/php/opcache.ini later is checked
# without editing this script and no ini rendering has to be guessed here.
OPCACHE_REPORT="$(php -d error_reporting=0 -r '
$expected = parse_ini_file($argv[1], false, INI_SCANNER_RAW);
if (!is_array($expected) || $expected === []) { fwrite(STDERR, "unparsable\n"); exit(2); }
$norm = static function (?string $v): string {
    $v = strtolower(trim((string) $v));
    if (in_array($v, ["1", "on", "true", "yes"], true)) return "1";
    if (in_array($v, ["0", "off", "false", "no", "disable", ""], true)) return "0";
    return $v;
};
foreach ($expected as $key => $want) {
    $have = ini_get($key);
    if ($have === false) { printf("  FAIL  %s is not a known directive here — is OPcache loaded?\n", $key); continue; }
    if ($norm($have) === $norm((string) $want)) { printf("  ok    %s = %s\n", $key, $have); }
    else { printf("  FAIL  %s = %s, expected %s\n", $key, $have === "" ? "(empty)" : $have, $want); }
}
' "$OPCACHE_INI" 2>/dev/null)" || {
    echo "could not read the effective OPcache directives" >&2
    exit 2
}

if [ -z "$OPCACHE_REPORT" ]; then
    echo "no directives parsed from $OPCACHE_INI" >&2
    exit 2
fi

echo "$OPCACHE_REPORT"
FAILURES=$((FAILURES + $(printf '%s\n' "$OPCACHE_REPORT" | grep -c '^  FAIL' || true)))
CHECKED=$((CHECKED + $(printf '%s\n' "$OPCACHE_REPORT" | grep -c '^  ' || true)))

# The values above are read through the CLI SAPI. They are the same ini directives
# the FPM SAPI loads only when the file is installed for both, which is what the
# install block in deploy/php/opcache.ini does and what this checks.
FPM_CONF_DIR="${PHP_FPM_CONF_DIR:-$(php --ini 2>/dev/null | sed -n 's/^Scan for additional .ini files in: //p' | head -n 1 | sed 's#/cli$#/fpm/conf.d#;s#/cli/#/fpm/#')}"

count
if [ -n "$FPM_CONF_DIR" ] && [ -d "$FPM_CONF_DIR" ]; then
    if ls "$FPM_CONF_DIR" 2>/dev/null | grep -q 'opcache'; then
        pass "an opcache ini is installed in $FPM_CONF_DIR"
    else
        fail "no opcache ini in $FPM_CONF_DIR — PHP-FPM is running without these directives"
    fi
else
    fail "PHP-FPM conf.d not found (set PHP_FPM_CONF_DIR)"
fi

# ------------------------------------------------------------- PHP-FPM pool

echo
echo "PHP-FPM pool (docs/production-operations.md, PHP-FPM pool sizing)"

POOL_DIR="${PHP_FPM_POOL_DIR:-$(printf '%s\n' "$FPM_CONF_DIR" | sed 's#/conf.d$#/pool.d#')}"

if [ -n "$POOL_DIR" ] && [ -d "$POOL_DIR" ]; then
    POOL_TEXT="$(cat "$POOL_DIR"/*.conf 2>/dev/null || true)"

    for KEY in pm.max_children pm.max_requests request_terminate_timeout pm.status_path; do
        count
        VALUE="$(printf '%s\n' "$POOL_TEXT" | sed -n "s/^[[:space:]]*${KEY}[[:space:]]*=[[:space:]]*//p" | head -n 1)"

        if [ -z "$VALUE" ]; then
            fail "$KEY is not set in $POOL_DIR"
        elif [ "$KEY" = "pm.max_requests" ] && [ "$VALUE" != "500" ]; then
            fail "$KEY = $VALUE, expected 500"
        else
            pass "$KEY = $VALUE"
        fi
    done

    GLOBAL_CONF="$POOL_DIR/php-fpm.conf"
    [ -f "$GLOBAL_CONF" ] || GLOBAL_CONF="$(dirname -- "$POOL_DIR")/php-fpm.conf"

    count
    VALUE="$(sed -n 's/^[[:space:]]*process_control_timeout[[:space:]]*=[[:space:]]*//p' "$GLOBAL_CONF" 2>/dev/null | sed 's/[[:space:]]*;.*$//;s/[[:space:]]*$//' | tail -n 1)"

    if [ -z "$VALUE" ]; then
        fail "process_control_timeout is not set in $GLOBAL_CONF"
    elif [ "$VALUE" != "3s" ] && [ "$VALUE" != "3" ]; then
        fail "process_control_timeout = $VALUE, expected 3s — a reload cuts the requests that are still open"
    else
        pass "process_control_timeout = $VALUE"
    fi
else
    count
    fail "PHP-FPM pool.d not found (set PHP_FPM_POOL_DIR)"
fi

# ------------------------------------------------------------------- Redis

echo
echo "Redis (deploy/redis/edugames.conf)"

REDIS_CLI="${REDIS_CLI:-redis-cli}"

REDIS_TARGET="$(cd "$APP_ROOT" && as_app php -d error_reporting=0 -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$redis = (new Illuminate\Support\ConfigurationUrlParser)->parseConfiguration($app["config"]["database.redis.default"]);
foreach (["host", "port", "username", "password"] as $key) { echo "redis.", $key, "=", $redis[$key] ?? "", "\n"; }
' 2>/dev/null || true)"

redis_target() {
    printf '%s\n' "$REDIS_TARGET" | sed -n "s/^redis\.$1=//p" | head -n 1
}

REDIS_HOST="$(redis_target host)"
REDIS_PORT="$(redis_target port)"
REDIS_USERNAME="$(redis_target username)"
REDIS_PASSWORD="$(redis_target password)"

if [ -z "$REDIS_HOST" ] || [ -z "$REDIS_PORT" ]; then
    count
    fail "could not read the Redis host and port through the application configuration"
elif command -v "$REDIS_CLI" >/dev/null 2>&1; then
    echo "  asking $REDIS_HOST:$REDIS_PORT"

    redis_get() {
        KEY="$1"
        set -- -h "$REDIS_HOST" -p "$REDIS_PORT"
        [ -z "$REDIS_USERNAME" ] || set -- "$@" --user "$REDIS_USERNAME"
        if [ -n "$REDIS_PASSWORD" ]; then
            REDISCLI_AUTH="$REDIS_PASSWORD" "$REDIS_CLI" "$@" config get "$KEY" 2>/dev/null | tail -n 1
        else
            "$REDIS_CLI" "$@" config get "$KEY" 2>/dev/null | tail -n 1
        fi
    }

    count
    POLICY="$(redis_get maxmemory-policy)"
    if [ "$POLICY" = "noeviction" ]; then
        pass "maxmemory-policy = noeviction"
    else
        fail "maxmemory-policy = ${POLICY:-unknown} — an evicting policy discards queued jobs"
    fi

    count
    APPEND="$(redis_get appendonly)"
    if [ "$APPEND" = "yes" ]; then
        pass "appendonly = yes"
    else
        fail "appendonly = ${APPEND:-unknown} — a restart loses the jobs in flight"
    fi

    count
    MAXMEMORY="$(redis_get maxmemory)"
    if [ -n "$MAXMEMORY" ] && [ "$MAXMEMORY" != "0" ]; then
        pass "maxmemory = $MAXMEMORY"
    else
        fail "maxmemory is unset — noeviction cannot bound what Redis takes from the host"
    fi

    count
    BIND="$(redis_get bind)"
    if printf '%s\n' "$BIND" | grep -qE '^-?(127\.[0-9.]+|::1)( -?(127\.[0-9.]+|::1))*$'; then
        pass "bind = $BIND"
    else
        fail "bind = ${BIND:-every address} — only loopback clients use this instance"
    fi

    count
    PROTECTED="$(redis_get protected-mode)"
    if [ "$PROTECTED" = "yes" ]; then
        pass "protected-mode = yes"
    else
        fail "protected-mode = ${PROTECTED:-unknown}, expected yes"
    fi
else
    count
    fail "$REDIS_CLI not on PATH (set REDIS_CLI)"
fi

echo
echo "Database session (config/database.php)"

count
DB_TIMESTAMPS="$(cd "$APP_ROOT" && as_app php -d error_reporting=0 -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = Illuminate\Support\Facades\DB::connection();
if (! in_array($db->getDriverName(), ["mysql", "mariadb"], true)) { echo "driver:", $db->getDriverName(); exit; }
echo (int) $db->selectOne("select @@session.explicit_defaults_for_timestamp as v")->v;
' 2>/dev/null || true)"

if [ "$DB_TIMESTAMPS" = "1" ]; then
    pass "explicit_defaults_for_timestamp = 1 on the application session"
elif [ -z "$DB_TIMESTAMPS" ]; then
    fail "could not read explicit_defaults_for_timestamp through the application connection"
else
    fail "explicit_defaults_for_timestamp = $DB_TIMESTAMPS — a migration would give NOT NULL TIMESTAMP columns an implicit default"
fi

count
DB_ZONES="$(cd "$APP_ROOT" && as_app php -d error_reporting=0 -r '
require "vendor/autoload.php";
$app = require "bootstrap/app.php";
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
$db = Illuminate\Support\Facades\DB::connection();
echo "driver=", $db->getDriverName(), "\n";
if (! in_array($db->getDriverName(), ["mysql", "mariadb"], true)) { exit; }
$zones = $db->selectOne("select @@session.time_zone as session_zone, @@global.time_zone as server_zone, @@system_time_zone as system_zone");
$name = (string) $app["config"]["app.timezone"];
echo "zone.session=", $zones->session_zone, "\nzone.server=", $zones->server_zone, "\nzone.system=", $zones->system_zone, "\nzone.application=", $name, "\n";
$dates = [gmdate("Y")."-01-15 12:00:00", gmdate("Y")."-07-15 12:00:00"];
foreach (["session" => $zones->session_zone, "server" => $zones->server_zone] as $key => $zone) {
    echo "offsets.", $key, "=", implode(",", array_map(static fn ($date) => $db->selectOne("select timestampdiff(second, ?, convert_tz(?, ?, ?)) as seconds", [$date, $date, "+00:00", $zone])->seconds, $dates)), "\n";
}
echo "offsets.application=", implode(",", array_map(static fn ($date) => (new DateTimeZone($name))->getOffset(new DateTimeImmutable($date, new DateTimeZone("UTC"))), $dates)), "\n";
' 2>/dev/null || true)"

db_zone() {
    printf '%s\n' "$DB_ZONES" | sed -n "s/^$1=//p" | head -n 1
}

ZONE_REPORT="session $(db_zone zone.session), server $(db_zone zone.server), system $(db_zone zone.system), application $(db_zone zone.application)"
APP_OFFSETS="$(db_zone offsets.application)"

if [ -z "$APP_OFFSETS" ]; then
    fail "could not read the database time zones through the application connection"
elif [ "$(db_zone offsets.session)" = "$APP_OFFSETS" ] && [ "$(db_zone offsets.server)" = "$APP_OFFSETS" ]; then
    pass "one clock: $ZONE_REPORT"
else
    fail "the database clock and the application clock differ, so stored times shift: $ZONE_REPORT"
fi

echo
if [ "$FAILURES" -gt 0 ]; then
    echo "$FAILURES of $CHECKED checked setting(s) failed."
    exit 1
fi

echo "All $CHECKED runtime settings hold."
