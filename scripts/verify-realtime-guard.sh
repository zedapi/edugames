#!/usr/bin/env bash
set -u

usage() {
    cat <<'USAGE'
usage: scripts/verify-realtime-guard.sh <base-url> [options]

Checks the /app/ guard that scripts/install-realtime-nginx.sh renders from
deploy/nginx/realtime.conf.template: the Pusher handshake for the exact app key
is proxied, and everything else under the prefix is refused by nginx itself.

  --host=<name>         Host header to send
  --key=<key>           the Reverb app key; also read from $REVERB_APP_KEY,
                        which is how the installer passes it
  --allow-no-upstream   accept 502/503 for the key's handshake, for a run where
                        nothing listens on the Reverb port (CI). Without it the
                        handshake must answer 101

Checks:
  - the scanner paths seen in production, and a key-shaped path that is not the
    key, answer 404 with AND without a websocket handshake;
  - every refusal carries X-Edge-Guard, so it is nginx's own and not the front
    controller answering 404 for a guard that is no longer there;
  - the raw forms /app//<key>, /app/./<key> and /app/x/../<key> are refused,
    although nginx normalises them onto the key's location;
  - with a key: that key answers 404 without an Upgrade header and with a junk
    one, and its handshake answers 101 — not 401, 403, 429 or a redirect, each
    of which would mean something other than the broadcast server answered;
  - with a key: the handshake response carries no X-Powered-By.

Exit 0 = every check holds. Exit 1 = one does not.
USAGE
}

BASE=""
HOST=""
KEY="${REVERB_APP_KEY:-}"
ALLOW_NO_UPSTREAM=0
for arg in "$@"; do
    case "$arg" in
        --host=*) HOST="${arg#--host=}" ;;
        --key=*) KEY="${arg#--key=}" ;;
        --allow-no-upstream) ALLOW_NO_UPSTREAM=1 ;;
        -h|--help) usage; exit 0 ;;
        -*) usage; exit 1 ;;
        *) BASE="$arg" ;;
    esac
done

[ -n "$BASE" ] || { usage; exit 1; }
BASE="${BASE%/}"

HOST_ARGS=()
[ -n "$HOST" ] && HOST_ARGS=(-H "Host: $HOST")

WRONG_KEY="/app/aaaaaaaabbbbbbbbcccc"
SCANNER_PATHS=("/app/.env" "/app/config.yml" "/app/phpinfo.php" "/app/.git/config")

# --path-as-is keeps the raw forms raw: curl would otherwise resolve `.` and
# `..` itself and the normalisation checks below would test nothing.
CURL_BASE=(-s -m 10 --http1.1 --path-as-is)

# The nonce is generated, not written down: a literal base64 one reads as a
# credential to the secret scanner, and a real client sends a fresh one anyway.
# A 101 leaves curl waiting for frames, so the handshake probes time out rather
# than complete — 3s, not the 10s the plain probes get, because two of them sit
# in the deploy's critical path.
handshake_curl() {
    curl "${CURL_BASE[@]}" -m 3 "${HOST_ARGS[@]}" \
        -H 'Connection: Upgrade' -H 'Upgrade: websocket' \
        -H 'Sec-WebSocket-Version: 13' \
        -H "Sec-WebSocket-Key: $(openssl rand -base64 16)" "$@"
}

status() { curl "${CURL_BASE[@]}" -o /dev/null "${HOST_ARGS[@]}" "$@" -w '%{http_code}'; }
handshake() { handshake_curl -o /dev/null "$1" -w '%{http_code}'; }
headers() { curl "${CURL_BASE[@]}" -D - -o /dev/null "${HOST_ARGS[@]}" "$@" 2>/dev/null; }
handshake_headers() { handshake_curl -D - -o /dev/null "$1" 2>/dev/null; }

# Transient edge or proxy failures sometimes answer 000; retry briefly so a deploy
# does not roll back over a flake (measured: /app/./<key> handshake during release).
handshake_retry() {
    local url="$1"
    local attempt code=""
    for attempt in 1 2 3 4; do
        code="$(handshake "$url")"
        if [ "$code" != "000" ] && [ -n "$code" ]; then
            printf '%s' "$code"
            return 0
        fi
        sleep 1
    done
    printf '%s' "${code:-000}"
}

FAILED=0
report() {
    local verdict="$1" message="$2"
    printf '  %-4s %s\n' "$verdict" "$message"
    [ "$verdict" = "FAIL" ] && FAILED=1
    return 0
}

guarded() {
    headers "$1" | grep -qi '^x-edge-guard:'
}

echo "verify-realtime-guard: $BASE${HOST:+ (Host: $HOST)}"

for path in "${SCANNER_PATHS[@]}" "$WRONG_KEY"; do
    plain="$(status "$BASE$path")"
    upgraded="$(handshake "$BASE$path")"

    if [ "$plain" != "404" ] || [ "$upgraded" != "404" ]; then
        report "FAIL" "$path answered plain=$plain handshake=$upgraded, want 404 and 404"
    elif ! guarded "$BASE$path"; then
        report "FAIL" "$path answered 404 without X-Edge-Guard: the refusal is not the guard's, so the guard may be gone"
    else
        report "ok" "$path refused 404 by the guard, with and without a handshake"
    fi
done

# The read-aloud locations of the same fragment. They carry their own
# X-Edge-Guard value, so the Reverb marker above says nothing about them: with
# `X-Edge-Guard "speech"` deleted these probes are the only thing that notices.
SPEECH_LIVE="/speech/v1/stt/live"
SPEECH_TTS="/speech/v1/tts"

plain="$(status "$BASE$SPEECH_LIVE")"
if [ "$plain" = "404" ] && guarded "$BASE$SPEECH_LIVE"; then
    report "ok" "$SPEECH_LIVE without an Upgrade header refused 404 by the guard"
else
    report "FAIL" "$SPEECH_LIVE without an Upgrade header answered $plain, want a 404 carrying X-Edge-Guard"
fi

junk="$(status -H 'Connection: Upgrade' -H 'Upgrade: h2c' "$BASE$SPEECH_LIVE")"
if [ "$junk" = "404" ]; then
    report "ok" "$SPEECH_LIVE with a non-websocket Upgrade value refused 404"
else
    report "FAIL" "$SPEECH_LIVE with a non-websocket Upgrade value answered $junk, want 404"
fi

# Each of these normalises onto the exact location; only its $request_uri test
# refuses them, and proxy_pass would otherwise forward the raw line upstream.
for raw in "/speech//v1/stt/live" "/speech/v1/./stt/live" "/speech/v1/x/../stt/live"; do
    raw_status="$(handshake_retry "$BASE$raw")"
    if [ "$raw_status" = "404" ]; then
        report "ok" "$raw refused 404 although it normalises onto the live socket"
    else
        report "FAIL" "$raw answered $raw_status, want 404"
    fi
done

upgraded="$(handshake_retry "$BASE$SPEECH_LIVE")"
case "$upgraded" in
    101)
        report "ok" "the live socket's handshake answered 101 from the speech service"
        ;;
    401|403|426)
        report "ok" "the live socket's handshake reached the speech service, which refused it ($upgraded): the proxy hop works"
        ;;
    502|503|504)
        if [ "$ALLOW_NO_UPSTREAM" -eq 1 ]; then
            report "ok" "the live socket's handshake reached the proxy ($upgraded, no upstream listening, allowed)"
        else
            report "FAIL" "the live socket's handshake answered $upgraded: nothing is listening on the speech port"
        fi
        ;;
    *)
        report "FAIL" "the live socket's handshake answered $upgraded, want 101 or the service's own refusal"
        ;;
esac

tts_get="$(status "$BASE$SPEECH_TTS")"
if [ "$tts_get" = "405" ]; then
    report "ok" "$SPEECH_TTS refused a GET with 405"
else
    report "FAIL" "$SPEECH_TTS answered a GET with $tts_get, want 405"
fi

for raw in "/speech//v1/tts" "/speech/v1/./tts"; do
    raw_status="$(status -X POST "$BASE$raw")"
    if [ "$raw_status" = "404" ]; then
        report "ok" "$raw refused 404 although it normalises onto the speech endpoint"
    else
        report "FAIL" "$raw answered $raw_status, want 404"
    fi
done

tts_options="$(status -X OPTIONS "$BASE$SPEECH_TTS")"
if [ "$tts_options" = "405" ]; then
    report "ok" "$SPEECH_TTS refused a preflight with 405"
else
    report "FAIL" "$SPEECH_TTS answered a preflight with $tts_options: the service names its allowed origins before it authenticates, and this host would publish that answer"
fi

# The two locations are exact on purpose: the speech service answers for more than
# one key and its mint endpoint sits on the same prefix. A later `^~ /speech/`
# would proxy all of it, and only a probe on a path this vhost must NOT serve can
# see that — the marker is the tell, because every refusal of ours carries it.
for closed in "/speech/v1/tokens" "/speech/metrics" "/speech/v1/usage" "/speech/"; do
    if guarded "$BASE$closed"; then
        report "FAIL" "$closed answered with X-Edge-Guard: a speech location is serving a path this vhost must not proxy"
    else
        report "ok" "$closed is not served by a speech location"
    fi
done

if [ -z "$KEY" ]; then
    report "skip" "no REVERB_APP_KEY given: the key's own checks did not run"
    [ "$FAILED" -eq 0 ] || { echo "verify-realtime-guard: FAILED"; exit 1; }
    echo "verify-realtime-guard: ok"
    exit 0
fi

if printf '%s\n' "$KEY" | grep -qE '^[A-Za-z0-9._~-]{8,128}$'; then
    report "ok" "REVERB_APP_KEY is renderable into an nginx location"
else
    report "FAIL" "REVERB_APP_KEY is outside ^[A-Za-z0-9._~-]{8,128}\$: the installer would refuse to write the file"
fi

KEY_PATH="/app/$KEY"

plain="$(status "$BASE$KEY_PATH")"
if [ "$plain" = "404" ]; then
    report "ok" "the key without an Upgrade header refused 404"
else
    report "FAIL" "the key without an Upgrade header answered $plain, want 404"
fi

junk="$(status -H 'Connection: Upgrade' -H 'Upgrade: h2c' "$BASE$KEY_PATH")"
if [ "$junk" = "404" ]; then
    report "ok" "the key with a non-websocket Upgrade value refused 404"
else
    report "FAIL" "the key with a non-websocket Upgrade value answered $junk, want 404"
fi

# nginx selects the key's location on the normalised URI, so each of these
# reaches it; only the $request_uri test inside it refuses them.
for raw in "/app//$KEY" "/app/./$KEY" "/app/x/../$KEY"; do
    raw_status="$(handshake_retry "$BASE$raw")"
    if [ "$raw_status" = "404" ]; then
        report "ok" "$(printf '%s' "$raw" | sed "s|$KEY|<key>|") refused 404 although it normalises onto the key"
    else
        report "FAIL" "$(printf '%s' "$raw" | sed "s|$KEY|<key>|") answered $raw_status, want 404"
    fi
done

upgraded="$(handshake_retry "$BASE$KEY_PATH")"
case "$upgraded" in
    101)
        report "ok" "the key's handshake answered 101 from the broadcast server"
        ;;
    502|503)
        if [ "$ALLOW_NO_UPSTREAM" -eq 1 ]; then
            report "ok" "the key's handshake reached the proxy ($upgraded, no upstream listening, allowed)"
        else
            report "FAIL" "the key's handshake answered $upgraded: nothing is listening on the Reverb port"
        fi
        ;;
    *)
        report "FAIL" "the key's handshake answered $upgraded, want 101 — something other than the broadcast server answered it"
        ;;
esac

if [ "$upgraded" = "101" ]; then
    if handshake_headers "$BASE$KEY_PATH" | grep -qi '^x-powered-by'; then
        report "FAIL" "the handshake response still names the broadcast server in X-Powered-By"
    else
        report "ok" "the handshake response carries no X-Powered-By"
    fi
elif [ "$ALLOW_NO_UPSTREAM" -eq 1 ]; then
    report "skip" "no upstream, so the banner check could not run"
fi

[ "$FAILED" -eq 0 ] || { echo "verify-realtime-guard: FAILED"; exit 1; }
echo "verify-realtime-guard: ok"
