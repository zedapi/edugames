#!/usr/bin/env bash
set -uo pipefail

# Cases for scripts/install-realtime-nginx.sh. The guard it renders is the only
# thing standing between a scanner and the broadcast server's handshake, and the
# value it renders lives outside the repository, so the renderer's refusals are
# as load-bearing as its output.

SCRIPT_DIR="$(cd "$(dirname "${BASH_SOURCE[0]}")" && pwd)"
REPO_DIR="$(dirname "$SCRIPT_DIR")"
INSTALLER="$SCRIPT_DIR/install-realtime-nginx.sh"
PHP_BIN="${PHP_BIN:-php}"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

FAILED=0
pass() { printf '  ok   %s\n' "$1"; }
fail() { printf '  FAIL %s\n' "$1"; FAILED=1; }
skip() { printf '  skip %s\n' "$1"; }

KEY=citestkeyaaaa0000001
EXPLICIT=(--key="$KEY" --reverb-port=8080 --game-online-port=3100 --online-quiz-port=3200)
RAW_TEST='if ($request_uri !~ "^/app/'"$KEY"'(\?|$)") {'
RAW_TEST_ESCAPED='if ($request_uri !~ "^/app/aa\.bb\-cc_dd0000(\?|$)") {'

run() { bash "$INSTALLER" "$@" > "$WORK/out" 2> "$WORK/err"; }

echo "install-realtime-nginx cases"

if run "${EXPLICIT[@]}" --dry-run; then
    if grep -q "^location = /app/$KEY {\$" "$WORK/out" \
        && grep -q '^location \^~ /app/ {$' "$WORK/out" \
        && grep -q 'proxy_pass http://127.0.0.1:8080;' "$WORK/out" \
        && grep -q 'proxy_hide_header X-Powered-By;' "$WORK/out" \
        && [ "$(grep -c 'add_header X-Edge-Guard "realtime" always;' "$WORK/out")" -eq 2 ] \
        && grep -Fq "$RAW_TEST" "$WORK/out" \
        && grep -q 'if ($http_upgrade !~\* "\^websocket\$") {' "$WORK/out"; then
        pass "renders both locations, the upstream port, the banner strip, both guard markers and both refusal tests"
    else
        fail "rendered output is missing one of the guard's parts"
    fi
else
    fail "valid explicit values did not render: $(cat "$WORK/err")"
fi

if ! grep -qE '__[A-Z_]+__' "$WORK/out"; then
    pass "no placeholder survives a render"
else
    fail "a placeholder survived: $(grep -oE '__[A-Z_]+__' "$WORK/out" | sort -u | tr '\n' ' ')"
fi

# The read-aloud locations: the upstream path is the line that decides whether a
# handshake reaches the service's router or its 404, and the connection ceiling is
# a directive argument, so an unusable value stops the install rather than writing
# a configuration nginx refuses to load.
if run "${EXPLICIT[@]}" --speech-port=8771 --speech-live-conn=3 --dry-run; then
    if grep -q '^location = /speech/v1/stt/live {$' "$WORK/out" \
        && grep -q '^location = /speech/v1/tts {$' "$WORK/out" \
        && grep -q 'proxy_pass http://127.0.0.1:8771/v1/stt/live;' "$WORK/out" \
        && grep -q 'proxy_pass http://127.0.0.1:8771/v1/tts;' "$WORK/out" \
        && grep -q 'limit_conn edugames_speech_live 3;' "$WORK/out" \
        && [ "$(grep -c 'add_header X-Edge-Guard "speech" always;' "$WORK/out")" -eq 2 ]; then
        pass "renders both speech locations with their upstream paths, the connection ceiling and both guard markers"
    else
        fail "the rendered speech locations are missing one of their parts"
    fi
else
    fail "valid speech values did not render: $(cat "$WORK/err")"
fi

if run "${EXPLICIT[@]}" --dry-run && grep -q 'proxy_pass http://127.0.0.1:8770/v1/stt/live;' "$WORK/out"; then
    pass "the speech port falls back to the committed 8770"
else
    fail "the speech port has no default"
fi

# The ceiling is the service's own pool, so a classroom of six readers behind one
# school gateway is served and only a loop is refused.
if run "${EXPLICIT[@]}" --dry-run && grep -q 'limit_conn edugames_speech_live 6;' "$WORK/out"; then
    pass "the connection ceiling defaults to the production pool's six slots"
else
    fail "the connection ceiling does not default to the pool's size"
fi

# Every refusal of ours is identified by the marker, so a probe on a path this vhost
# must not proxy reads it; that is only true while both locations are exact.
if [ "$(grep -cE '^location = /speech/' "$WORK/out")" -eq 2 ] \
    && ! grep -nE '^location +[~^]' "$WORK/out" | grep -q 'speech'; then
    pass "both speech locations are exact, so the mint endpoint is not proxied here"
else
    fail "a speech location is a prefix or regex match: this vhost would front every key the service holds"
fi

if [ "$(grep -c 'add_header X-Content-Type-Options "nosniff" always;' "$WORK/out")" -eq 2 ] \
    && [ "$(grep -c 'add_header X-Frame-Options "SAMEORIGIN" always;' "$WORK/out")" -eq 2 ] \
    && [ "$(grep -c 'add_header Strict-Transport-Security' "$WORK/out")" -eq 2 ]; then
    pass "both speech locations repeat the three security headers a declaring level does not inherit"
else
    fail "a speech location declares add_header and so drops the three inherited security headers"
fi

if ! run "${EXPLICIT[@]}" --speech-live-conn=0 --dry-run && grep -q 'SPEECH_LIVE_CONN is not a connection ceiling' "$WORK/err"; then
    pass "a connection ceiling of 0 is refused"
else
    fail "a connection ceiling of 0 rendered into limit_conn"
fi

if ! run "${EXPLICIT[@]}" --speech-port=0 --dry-run && grep -q 'SPEECH_PORT is not a port' "$WORK/err"; then
    pass "a speech port of 0 is refused"
else
    fail "a speech port of 0 rendered into proxy_pass"
fi

# A key with a regex metacharacter must be escaped in the $request_uri test, or
# the raw-form refusal silently accepts more than the key.
if run --key='aa.bb-cc_dd0000' --dry-run \
    && grep -Fq "$RAW_TEST_ESCAPED" "$WORK/out"; then
    pass "a key containing . or - is escaped inside the raw-URI test"
else
    fail "a regex metacharacter in the key reached the raw-URI test unescaped"
fi

if ! run --key="" --reverb-port=8080 --dry-run && grep -q 'REVERB_APP_KEY is empty' "$WORK/err"; then
    pass "an empty key stops the render"
else
    fail "an empty key was rendered into a location"
fi

if ! run --key='abc"def;root /etc' --dry-run && grep -q 'not renderable into an nginx location' "$WORK/err"; then
    pass "a key that could end the directive stops the render"
else
    fail "a key with nginx syntax in it was rendered"
fi

if ! run --key=short --dry-run; then
    pass "a key below the minimum length stops the render"
else
    fail "a 5-character key was rendered"
fi

if ! run --key="$KEY" --reverb-port='80; return 200' --dry-run && grep -q 'is not a port' "$WORK/err"; then
    pass "a port that is not a number stops the render"
else
    fail "a non-numeric port was rendered into proxy_pass"
fi


if ! run "${EXPLICIT[@]}" --server-path=/ws --dry-run && grep -q 'canonical-path.conf exempts' "$WORK/err"; then
    pass "a prefix canonical-path.conf does not exempt stops the render"
else
    fail "a prefix whose long-polling handshake would be 301'd was rendered"
fi

if run "${EXPLICIT[@]}" --chess-port=3310 --dry-run \
    && grep -q '^location \^~ /socket.io-chess/ {$' "$WORK/out" \
    && grep -q 'proxy_pass http://127.0.0.1:3310;' "$WORK/out"; then
    pass "the chess location renders on the port it was given"
else
    fail "the chess location did not render on --chess-port"
fi

if run "${EXPLICIT[@]}" --dry-run && grep -q 'proxy_pass http://127.0.0.1:3300;' "$WORK/out"; then
    pass "the chess port defaults to production's 3300"
else
    fail "the chess port has no default"
fi

if ! run "${EXPLICIT[@]}" --chess-port=99999 --dry-run && grep -q 'CHESS_PORT is not a port' "$WORK/err"; then
    pass "a chess port out of range stops the render"
else
    fail "an out-of-range chess port was rendered"
fi

grep -q 'socket\\.io-chess' "$REPO_DIR/deploy/nginx/canonical-path.conf" \
    && pass "canonical-path.conf exempts the chess prefix from the trailing-slash 301" \
    || fail "canonical-path.conf does not exempt /socket.io-chess/, so every chess handshake would be redirected"

grep -qE '\^/\(socket\\.io\|socket\\.io-quiz\|socket\\.io-chess\|app\|speech\)/' "$REPO_DIR/deploy/nginx/canonical-path.conf" \
    && pass "canonical-path.conf exempts the speech prefix, so its own locations issue the refusal" \
    || fail "canonical-path.conf does not exempt /speech/, so a duplicate-slash handshake is answered 301 before either location is selected"

cat > "$WORK/template" <<'TPL'
location = /app/__REVERB_APP_KEY__ { proxy_pass http://127.0.0.1:__REVERB_PUBLISH_PORT__; }
location = /__A_NEW_PLACEHOLDER__ { return 404; }
TPL
if ! run "${EXPLICIT[@]}" --template="$WORK/template" --dry-run \
    && grep -q 'unrendered placeholder' "$WORK/err"; then
    pass "a placeholder the renderer does not know stops the install"
else
    fail "an unknown placeholder would have been installed literally"
fi

# The .env reader. phpdotenv is the only parser whose answer matters, because the
# application reads the same file with it; a shell reader disagrees over all of
# the forms below, and each disagreement renders a guard for a key the page does
# not publish.
# Written before the reader's own cases, because the missing-PHP case below needs a
# readable .env whether or not this checkout can run phpdotenv: without it that case
# fails on the file rather than on the interpreter, which is how CI first saw it red.
cat > "$WORK/.env" <<ENV
APP_URL=https://edugames.uz
REVERB_APP_KEY=wrongfirstvalue0001
export GAME_ONLINE_PORT=3100
ONLINE_QUIZ_PORT=3200 # the quiz port
CHESS_PORT=3310
REVERB_PUBLISH_PORT = 8080
REVERB_SERVER_PATH=
REVERB_APP_KEY="$KEY"
ENV

if [ -r "$REPO_DIR/vendor/autoload.php" ] && command -v "$PHP_BIN" >/dev/null 2>&1; then
    if run --env="$WORK/.env" --php="$PHP_BIN" --dry-run; then
        if grep -q "^location = /app/$KEY {\$" "$WORK/out" \
            && grep -q 'proxy_pass http://127.0.0.1:8080;' "$WORK/out" \
            && grep -q 'proxy_pass http://127.0.0.1:3100;' "$WORK/out" \
            && grep -q 'proxy_pass http://127.0.0.1:3200;' "$WORK/out" \
            && grep -q 'proxy_pass http://127.0.0.1:3310;' "$WORK/out"; then
            pass "the .env is read as the application reads it: last duplicate wins, export stripped, inline comment stripped, spaces around = tolerated, quotes stripped"
        else
            fail "the .env read disagrees with phpdotenv: $(grep -o 'location = /app/[A-Za-z0-9]*' "$WORK/out" | head -1)"
        fi
    else
        fail "a valid .env did not render: $(cat "$WORK/err")"
    fi

    printf 'REVERB_APP_KEY=\n' > "$WORK/empty.env"
    if ! run --env="$WORK/empty.env" --php="$PHP_BIN" --dry-run && grep -q 'REVERB_APP_KEY is empty' "$WORK/err"; then
        pass "an empty key in the .env stops the render"
    else
        fail "an empty key in the .env was rendered"
    fi
else
    skip "no vendor/autoload.php or no PHP at '$PHP_BIN': the .env reader was not exercised"
fi

# The installer refuses on vendor/autoload.php before it looks at --php, so this case
# only has an interpreter to miss where the reader could have run at all.
if [ -r "$REPO_DIR/vendor/autoload.php" ]; then
    if ! run --env="$WORK/.env" --php="$WORK/no-such-php" --dry-run && grep -q 'no PHP at' "$WORK/err"; then
        pass "a missing PHP stops the render rather than falling back to a shell parser"
    else
        fail "a missing PHP did not stop the .env read: $(cat "$WORK/err")"
    fi
else
    skip "no vendor/autoload.php: the installer refuses on the autoload path before --php"
fi

mkdir -p "$WORK/app/vendor"
if ! run --env="$WORK/.env" --app-root="$WORK/app" --php="$PHP_BIN" --dry-run \
    && grep -qF "no $WORK/app/vendor/autoload.php" "$WORK/err"; then
    pass "--app-root names the application whose vendor/ reads the .env"
else
    fail "--app-root was not used for the .env read: $(cat "$WORK/err")"
fi

if [ "$(id -u)" -ne 0 ]; then
    skip "not root: --read-as was not exercised with another user"
elif [ ! -d "$REPO_DIR/vendor/vlucas/phpdotenv" ] || ! command -v "$PHP_BIN" >/dev/null 2>&1; then
    skip "no vendor/vlucas/phpdotenv or no PHP at '$PHP_BIN': --read-as was not exercised"
elif ! chmod 0711 "$WORK" || ! runuser -u nobody -- test -x "$WORK" 2>/dev/null; then
    skip "nobody cannot enter $WORK: --read-as was not exercised"
else
    cp -r "$REPO_DIR/vendor/vlucas" "$REPO_DIR/vendor/phpoption" "$REPO_DIR/vendor/graham-campbell" "$WORK/app/vendor/"
    cat > "$WORK/app/vendor/autoload.php" <<'PHP'
<?php
touch(dirname(__DIR__).'/readers/'.getmypid());
spl_autoload_register(function (string $class): void {
    foreach (['Dotenv\\' => 'vlucas/phpdotenv/src', 'PhpOption\\' => 'phpoption/phpoption/src/PhpOption', 'GrahamCampbell\\ResultType\\' => 'graham-campbell/result-type/src'] as $prefix => $package) {
        if (str_starts_with($class, $prefix)) {
            require __DIR__.'/'.$package.'/'.str_replace('\\', '/', substr($class, strlen($prefix))).'.php';
        }
    }
});
PHP
    mkdir -m 1777 "$WORK/app/readers"
    chmod -R a+rX "$WORK/app"
    chmod 0644 "$WORK/.env"
    if run --env="$WORK/.env" --app-root="$WORK/app" --read-as=nobody --php="$PHP_BIN" --dry-run \
        && grep -q "^location = /app/$KEY {\$" "$WORK/out" \
        && [ "$(stat -c %U "$WORK/app/readers"/*)" = nobody ]; then
        pass "--read-as runs the application's vendor/ as that user and renders its key"
    else
        fail "--read-as did not read the .env as that user: $(ls -l "$WORK/app/readers") $(cat "$WORK/err")"
    fi
fi

TARGET="$WORK/realtime.conf"
if run "${EXPLICIT[@]}" --target="$TARGET" --test='true' --reload='true' && [ -f "$TARGET" ]; then
    pass "installs when the target does not exist yet"
else
    fail "a first install did not write the target: $(cat "$WORK/err")"
fi

# A websocket sends no credentials, so a staging host's auth_basic would answer the
# handshake 401 and the browser would prompt once per reconnect. Only the keyed
# handshake is exempt: the catch-all above it must keep whatever the server set.
KEYED="$(awk '/^location = .*\/app\//{f=1} f{print} f&&/^}/{exit}' "$TARGET")"
CATCHALL="$(awk '/^location \^~ .*\/app\/ \{/{f=1} f{print} f&&/^}/{exit}' "$TARGET")"
if printf '%s' "$KEYED" | grep -q 'auth_basic off;' \
    && ! printf '%s' "$CATCHALL" | grep -q 'auth_basic off;'; then
    pass "the keyed handshake is exempt from auth_basic and the catch-all is not"
else
    fail "auth_basic off is missing from the keyed handshake or leaked to the catch-all"
fi

BEFORE="$(find "$WORK" -name 'realtime.conf.bak-*' | wc -l)"
if run "${EXPLICIT[@]}" --target="$TARGET" --test='false' --reload='false' \
    && grep -q 'already current' "$WORK/out" \
    && [ "$(find "$WORK" -name 'realtime.conf.bak-*' | wc -l)" -eq "$BEFORE" ]; then
    pass "an unchanged render writes nothing, reloads nothing and keeps no backup"
else
    fail "a second identical run touched the host"
fi

printf 'stale\n' > "$TARGET"
if ! run "${EXPLICIT[@]}" --target="$TARGET" --test='false' --reload='true' \
    && [ "$(cat "$TARGET")" = "stale" ]; then
    pass "a failed config test restores the previous file"
else
    fail "a failed config test left the candidate installed"
fi

printf 'stale\n' > "$TARGET"
if ! run "${EXPLICIT[@]}" --target="$TARGET" --test='true' --reload='false' \
    && [ "$(cat "$TARGET")" = "stale" ]; then
    pass "a failed reload restores the previous file"
else
    fail "a failed reload left the candidate installed"
fi

# nginx refuses to load a configuration whose `include` names a missing file, so
# removing the target would take the vhost down rather than just the websocket.
rm -f "$TARGET"
if ! run "${EXPLICIT[@]}" --target="$TARGET" --test='false' --reload='true' \
    && [ -f "$TARGET" ] \
    && grep -q 'Placeholder written by' "$TARGET" \
    && ! grep -q 'proxy_pass' "$TARGET"; then
    pass "a failed first install leaves a parseable placeholder, not a missing file"
else
    fail "a failed first install left no file, so an include of it would be fatal"
fi

# A failed verify must NOT restore: the rendered guard refuses more than
# whatever preceded it, and on staging what preceded it was a fully open prefix.
rm -f "$TARGET"
run "${EXPLICIT[@]}" --target="$TARGET" --test='true' --reload='true'
printf 'stale\n' > "$TARGET"
cat > "$WORK/fake-verify" <<'FAKE'
#!/usr/bin/env bash
exit 1
FAKE
chmod +x "$WORK/fake-verify"
cp "$INSTALLER" "$WORK/install-copy.sh"
cp "$WORK/fake-verify" "$WORK/verify-realtime-guard.sh"
if ! bash "$WORK/install-copy.sh" "${EXPLICIT[@]}" --template="$REPO_DIR/deploy/nginx/realtime.conf.template" \
        --target="$TARGET" --test='true' --reload='true' --verify=http://127.0.0.1:1 > "$WORK/out" 2> "$WORK/err" \
    && grep -q 'proxy_pass' "$TARGET" \
    && grep -q 'it is still in place' "$WORK/err"; then
    pass "a failed verify keeps the guard it installed and still fails"
else
    fail "a failed verify restored the file the guard replaced"
fi

[ "$FAILED" -eq 0 ] || { echo "install-realtime-nginx cases: FAILED"; exit 1; }
echo "install-realtime-nginx cases: ok"
