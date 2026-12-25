#!/usr/bin/env bash
set -uo pipefail

usage() {
    cat <<'USAGE'
usage: scripts/install-realtime-nginx.sh (--env=<path> | --key=<key> [...]) [options]

Renders deploy/nginx/realtime.conf.template and installs it. The Reverb app key
is a host value, never committed, so the file nginx includes is generated rather
than copied.

Where the values come from — one of:
  --env=<path>          a Laravel .env, read through the vendored Dotenv so the
                        renderer and the application cannot disagree about it
  --key=<key>           the values given explicitly; then --env is not used.
                        Optional with it: --reverb-port, --game-online-port,
                        --online-quiz-port, --chess-port, --speech-port,
                        --speech-live-conn, --server-path

  --php=<bin>           PHP for the Dotenv read (default: php); needs
                        vendor/autoload.php under --app-root
  --app-root=<dir>      the application whose vendor/autoload.php reads --env
                        (default: this repository)
  --read-as=<user>      run that PHP as this user; give it whenever root renders
                        for an application another user can write
  --template=<path>     the template to render (default: the committed one)
  --target=<path>       the file to install (required unless --dry-run)
  --render-to=<path>    also write the rendered file here and keep it
  --reload=<command>    how to reload nginx (default: nginx -s reload)
  --test=<command>      how to check the config (default: nginx -t)
  --verify=<base-url>   run scripts/verify-realtime-guard.sh against this base
  --verify-host=<name>  Host header for the verify run
  --dry-run             print the rendered file, install nothing

Writes only when the rendered bytes differ from the installed file, so a deploy
that changes neither the key nor a port reloads nothing.

On a failed config test or reload the previous file is restored and nginx
reloaded again; where there was no previous file, a comment-only placeholder is
left behind, because an `include` of a missing file is a fatal nginx error. A
failed verify does NOT restore: the rendered guard refuses more than whatever
preceded it, so putting the old file back is the wrong direction. Either way
this exits non-zero.

Exit 0 = installed, or already current and verified.
USAGE
}

ENV_FILE=""
PHP_BIN="php"
APP_ROOT=""
READ_AS=""
TEMPLATE_OVERRIDE=""
TARGET=""
RENDER_TO=""
RELOAD_CMD="nginx -s reload"
TEST_CMD="nginx -t"
VERIFY_BASE=""
VERIFY_HOST=""
DRY_RUN=0
BACKUPS_KEPT=3

REVERB_APP_KEY=""
REVERB_PUBLISH_PORT=""
REVERB_SERVER_PATH=""
GAME_ONLINE_PORT=""
ONLINE_QUIZ_PORT=""
CHESS_PORT=""
SPEECH_PORT=""
SPEECH_LIVE_CONN=""
GAME_ONLINE_SOCKET_PATH=""
ONLINE_QUIZ_SOCKET_PATH=""
CHESS_SOCKET_PATH=""
EXPLICIT=0

for arg in "$@"; do
    case "$arg" in
        --env=*) ENV_FILE="${arg#--env=}" ;;
        --php=*) PHP_BIN="${arg#--php=}" ;;
        --app-root=*) APP_ROOT="${arg#--app-root=}" ;;
        --read-as=*) READ_AS="${arg#--read-as=}" ;;
        --key=*) REVERB_APP_KEY="${arg#--key=}"; EXPLICIT=1 ;;
        --reverb-port=*) REVERB_PUBLISH_PORT="${arg#--reverb-port=}"; EXPLICIT=1 ;;
        --game-online-port=*) GAME_ONLINE_PORT="${arg#--game-online-port=}"; EXPLICIT=1 ;;
        --online-quiz-port=*) ONLINE_QUIZ_PORT="${arg#--online-quiz-port=}"; EXPLICIT=1 ;;
        --chess-port=*) CHESS_PORT="${arg#--chess-port=}"; EXPLICIT=1 ;;
        --speech-port=*) SPEECH_PORT="${arg#--speech-port=}"; EXPLICIT=1 ;;
        --speech-live-conn=*) SPEECH_LIVE_CONN="${arg#--speech-live-conn=}"; EXPLICIT=1 ;;
        --server-path=*) REVERB_SERVER_PATH="${arg#--server-path=}"; EXPLICIT=1 ;;
        --template=*) TEMPLATE_OVERRIDE="${arg#--template=}" ;;
        --target=*) TARGET="${arg#--target=}" ;;
        --render-to=*) RENDER_TO="${arg#--render-to=}" ;;
        --reload=*) RELOAD_CMD="${arg#--reload=}" ;;
        --test=*) TEST_CMD="${arg#--test=}" ;;
        --verify=*) VERIFY_BASE="${arg#--verify=}" ;;
        --verify-host=*) VERIFY_HOST="${arg#--verify-host=}" ;;
        --dry-run) DRY_RUN=1 ;;
        -h|--help) usage; exit 0 ;;
        *) usage; exit 1 ;;
    esac
done

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_DIR="$(dirname "$SCRIPT_DIR")"
APP_ROOT="${APP_ROOT:-$REPO_DIR}"
TEMPLATE="${TEMPLATE_OVERRIDE:-$REPO_DIR/deploy/nginx/realtime.conf.template}"

die() { echo "install-realtime-nginx: $*" >&2; exit 1; }
log() { echo "install-realtime-nginx: $*"; }

as_reader() {
    if [ -z "$READ_AS" ] || [ "$(id -un)" = "$READ_AS" ]; then
        "$@"
    else
        runuser -u "$READ_AS" -- "$@"
    fi
}

[ -r "$TEMPLATE" ] || die "cannot read $TEMPLATE"
[ "$DRY_RUN" -eq 1 ] || [ -n "$TARGET" ] || { usage; exit 1; }
[ -n "$ENV_FILE" ] || [ "$EXPLICIT" -eq 1 ] || { usage; exit 1; }

# A .env is read by the application's own parser and by nothing else. A shell
# reader disagrees with it over `export `, inline comments, spaces around `=`,
# quoted names and a duplicated key — which phpdotenv resolves to its LAST
# occurrence, not its first — and every disagreement is a deploy that renders
# one key while the page publishes another.
if [ -n "$ENV_FILE" ] && [ "$EXPLICIT" -eq 0 ]; then
    [ -r "$ENV_FILE" ] || die "cannot read $ENV_FILE"
    [ -r "$APP_ROOT/vendor/autoload.php" ] \
        || die "no $APP_ROOT/vendor/autoload.php, so $ENV_FILE cannot be read the way the application reads it; pass --key and the ports explicitly instead"
    command -v "$PHP_BIN" >/dev/null 2>&1 || die "no PHP at '$PHP_BIN'; pass --php=<bin>, or --key and the ports explicitly"

    ENV_VALUES="$(as_reader "$PHP_BIN" -d error_reporting=0 -r '
        require $argv[1]."/vendor/autoload.php";
        $repository = Dotenv\Repository\RepositoryBuilder::createWithNoAdapters()
            ->addAdapter(Dotenv\Repository\Adapter\ArrayAdapter::class)
            ->immutable()
            ->make();
        Dotenv\Dotenv::create($repository, dirname($argv[2]), basename($argv[2]))->load();
        foreach (["REVERB_APP_KEY", "REVERB_PUBLISH_PORT", "REVERB_SERVER_PATH", "GAME_ONLINE_PORT", "ONLINE_QUIZ_PORT", "CHESS_PORT", "SPEECH_PORT", "SPEECH_LIVE_CONN", "GAME_ONLINE_SOCKET_PATH", "ONLINE_QUIZ_SOCKET_PATH", "CHESS_SOCKET_PATH"] as $name) {
            $value = $repository->get($name);
            if (str_contains((string) $value, "\n")) {
                fwrite(STDERR, $name." spans more than one line\n");
                exit(1);
            }
            echo $name."=".$value."\n";
        }
    ' "$APP_ROOT" "$ENV_FILE")" || die "reading $ENV_FILE through the application's Dotenv failed"

    while IFS='=' read -r name value; do
        case "$name" in
            REVERB_APP_KEY) REVERB_APP_KEY="$value" ;;
            REVERB_PUBLISH_PORT) REVERB_PUBLISH_PORT="$value" ;;
            REVERB_SERVER_PATH) REVERB_SERVER_PATH="$value" ;;
            GAME_ONLINE_PORT) GAME_ONLINE_PORT="$value" ;;
            ONLINE_QUIZ_PORT) ONLINE_QUIZ_PORT="$value" ;;
            CHESS_PORT) CHESS_PORT="$value" ;;
            SPEECH_PORT) SPEECH_PORT="$value" ;;
            SPEECH_LIVE_CONN) SPEECH_LIVE_CONN="$value" ;;
            GAME_ONLINE_SOCKET_PATH) GAME_ONLINE_SOCKET_PATH="$value" ;;
            ONLINE_QUIZ_SOCKET_PATH) ONLINE_QUIZ_SOCKET_PATH="$value" ;;
            CHESS_SOCKET_PATH) CHESS_SOCKET_PATH="$value" ;;
        esac
    done <<< "$ENV_VALUES"
fi

[ -n "$REVERB_PUBLISH_PORT" ] || REVERB_PUBLISH_PORT=8080
[ -n "$GAME_ONLINE_PORT" ] || GAME_ONLINE_PORT=3100
[ -n "$ONLINE_QUIZ_PORT" ] || ONLINE_QUIZ_PORT=3200
[ -n "$CHESS_PORT" ] || CHESS_PORT=3300
# The speech service listens on 8770 for both sites; config/speech.php carries the
# same default, and a host that moves it sets SPEECH_PORT in shared/.env.
[ -n "$SPEECH_PORT" ] || SPEECH_PORT=8770
# Two live sockets per address: a reading is one, and the second covers the window
# where a reconnect overlaps the socket it replaces.
[ -n "$SPEECH_LIVE_CONN" ] || SPEECH_LIVE_CONN=6

# The key lands inside an nginx `location =` prefix and inside a regex. Anything
# outside this set could end the directive or add a second one, so a key that
# cannot be rendered safely stops the install instead of producing a config that
# parses into something else.
[ -n "$REVERB_APP_KEY" ] || die "REVERB_APP_KEY is empty: the handshake has no URI to match"
printf '%s\n' "$REVERB_APP_KEY" | grep -qE '^[A-Za-z0-9._~-]{8,128}$' \
    || die "REVERB_APP_KEY is not renderable into an nginx location (allowed: 8-128 of A-Z a-z 0-9 . _ ~ -)"
REVERB_APP_KEY_RE="$(printf '%s' "$REVERB_APP_KEY" | sed -e 's/[.]/\\./g' -e 's/[-]/\\-/g')"

for pair in "REVERB_PUBLISH_PORT=$REVERB_PUBLISH_PORT" "GAME_ONLINE_PORT=$GAME_ONLINE_PORT" "ONLINE_QUIZ_PORT=$ONLINE_QUIZ_PORT" "CHESS_PORT=$CHESS_PORT" "SPEECH_PORT=$SPEECH_PORT"; do
    name="${pair%%=*}"; value="${pair#*=}"
    printf '%s\n' "$value" | grep -qE '^[1-9][0-9]{0,4}$' && [ "$value" -le 65535 ] \
        || die "$name is not a port: $value"
done

printf '%s\n' "$SPEECH_LIVE_CONN" | grep -qE '^[1-9][0-9]{0,2}$' \
    || die "SPEECH_LIVE_CONN is not a connection ceiling: $SPEECH_LIVE_CONN"

# deploy/nginx/canonical-path.conf hardcodes the trailing-slash exemption for
# these four prefixes and is not rendered, so a host that moved one of them
# would get a proxy location whose Socket.IO long-polling requests are 301'd
# away — the failure recorded as CR-02 in
# reports/production-readiness/2026-09-21-code-review.md. Refuse rather than
# render a prefix that file does not exempt. An empty value means "unset", which
# is the committed default for REVERB_SERVER_PATH.
for pair in "REVERB_SERVER_PATH=$REVERB_SERVER_PATH:" "GAME_ONLINE_SOCKET_PATH=$GAME_ONLINE_SOCKET_PATH:/socket.io" "ONLINE_QUIZ_SOCKET_PATH=$ONLINE_QUIZ_SOCKET_PATH:/socket.io-quiz" "CHESS_SOCKET_PATH=$CHESS_SOCKET_PATH:/socket.io-chess"; do
    name="${pair%%=*}"; rest="${pair#*=}"; value="${rest%:*}"; allowed="${rest##*:}"
    [ "$value" = "$allowed" ] || [ "$value" = "" ] \
        || die "$name is set to '$value'; deploy/nginx/canonical-path.conf exempts only '${allowed:-/app}' from its trailing-slash 301 and is not rendered, so moving this prefix would 301 away the long-polling handshake. Render that file from the same key first"
done

[ -n "$GAME_ONLINE_SOCKET_PATH" ] || GAME_ONLINE_SOCKET_PATH="/socket.io"
[ -n "$ONLINE_QUIZ_SOCKET_PATH" ] || ONLINE_QUIZ_SOCKET_PATH="/socket.io-quiz"
[ -n "$CHESS_SOCKET_PATH" ] || CHESS_SOCKET_PATH="/socket.io-chess"

RENDERED="$(cat "$TEMPLATE")"
RENDERED="${RENDERED//__REVERB_APP_KEY_RE__/$REVERB_APP_KEY_RE}"
RENDERED="${RENDERED//__REVERB_APP_KEY__/$REVERB_APP_KEY}"
RENDERED="${RENDERED//__REVERB_PUBLISH_PORT__/$REVERB_PUBLISH_PORT}"
RENDERED="${RENDERED//__REVERB_SERVER_PATH__/$REVERB_SERVER_PATH}"
RENDERED="${RENDERED//__GAME_ONLINE_PORT__/$GAME_ONLINE_PORT}"
RENDERED="${RENDERED//__GAME_ONLINE_SOCKET_PATH__/$GAME_ONLINE_SOCKET_PATH}"
RENDERED="${RENDERED//__ONLINE_QUIZ_PORT__/$ONLINE_QUIZ_PORT}"
RENDERED="${RENDERED//__ONLINE_QUIZ_SOCKET_PATH__/$ONLINE_QUIZ_SOCKET_PATH}"
RENDERED="${RENDERED//__CHESS_PORT__/$CHESS_PORT}"
RENDERED="${RENDERED//__CHESS_SOCKET_PATH__/$CHESS_SOCKET_PATH}"
RENDERED="${RENDERED//__SPEECH_PORT__/$SPEECH_PORT}"
RENDERED="${RENDERED//__SPEECH_LIVE_CONN__/$SPEECH_LIVE_CONN}"

# A placeholder the template gained and this script does not know would other-
# wise install a literal `__NAME__` into a location and 404 the handshake.
if printf '%s' "$RENDERED" | grep -qE '__[A-Z_]+__'; then
    die "unrendered placeholder left in the output: $(printf '%s' "$RENDERED" | grep -oE '__[A-Z_]+__' | sort -u | tr '\n' ' ')"
fi

STAGE="$(mktemp)"
trap 'rm -f "$STAGE"' EXIT
printf '%s\n' "$RENDERED" > "$STAGE"

if [ -n "$RENDER_TO" ]; then
    cp "$STAGE" "$RENDER_TO" || die "cannot write $RENDER_TO"
    log "rendered $(wc -c < "$RENDER_TO") bytes into $RENDER_TO"
fi

if [ "$DRY_RUN" -eq 1 ]; then
    if [ -n "$TARGET" ]; then
        log "dry run: would install $(wc -c < "$STAGE") bytes into $TARGET"
    elif [ -z "$RENDER_TO" ]; then
        cat "$STAGE"
    fi

    exit 0
fi

BACKUP=""
WROTE=0

# Never leave the include target missing: nginx refuses to load a configuration
# whose `include` names a file that is not there, so removing this file would
# take the whole vhost down rather than just the websocket.
placeholder() {
    cat > "$TARGET" <<'PLACEHOLDER'
# Placeholder written by scripts/install-realtime-nginx.sh after a failed first
# install. It proxies nothing, so realtime is down until the install succeeds,
# but the `include` that names this file still parses.
PLACEHOLDER
}

restore() {
    if [ -n "$BACKUP" ]; then
        cp "$BACKUP" "$TARGET" && log "restored $TARGET from $BACKUP"
    else
        placeholder && log "left a placeholder at $TARGET, which this run created"
    fi
    $RELOAD_CMD >/dev/null 2>&1 || log "reload after restore failed; nginx still holds the previous config in memory"
}

if [ -f "$TARGET" ] && cmp -s "$STAGE" "$TARGET"; then
    log "$TARGET already current, nothing written"
else
    if [ -f "$TARGET" ]; then
        BACKUP="$TARGET.bak-$(date +%Y%m%d-%H%M%S)-install"
        cp "$TARGET" "$BACKUP" || die "cannot back up $TARGET"
    fi

    install -m 0644 "$STAGE" "$TARGET" || die "cannot write $TARGET"
    WROTE=1
    log "installed $(wc -c < "$TARGET") bytes into $TARGET${BACKUP:+ (backup: $BACKUP)}"

    if ! $TEST_CMD; then
        restore
        die "config test failed, host unchanged"
    fi

    if ! $RELOAD_CMD; then
        restore
        die "reload failed, host unchanged"
    fi

    log "nginx reloaded"

    # Keep a short tail: this directory is one `include …/*.conf` away from
    # having every backup loaded as configuration.
    ls -1t "$TARGET".bak-*-install 2>/dev/null | tail -n +"$((BACKUPS_KEPT + 1))" | while IFS= read -r stale; do
        rm -f -- "$stale" && log "pruned $stale"
    done
fi

if [ -n "$VERIFY_BASE" ]; then
    VERIFY_ARGS=("$VERIFY_BASE")
    [ -n "$VERIFY_HOST" ] && VERIFY_ARGS+=("--host=$VERIFY_HOST")

    # The key goes through the environment, not the command line, so it does not
    # sit in `ps` for the length of the deploy.
    if ! REVERB_APP_KEY="$REVERB_APP_KEY" bash "$SCRIPT_DIR/verify-realtime-guard.sh" "${VERIFY_ARGS[@]}"; then
        if [ "$WROTE" -eq 1 ]; then
            die "verify failed against the guard this run installed; it is still in place, because it refuses more than what preceded it. Fix the cause or run deploy/release.sh rollback"
        fi
        die "verify failed against an unchanged $TARGET"
    fi
fi

exit 0
