#!/usr/bin/env bash
set -u

cd "$(dirname "$0")/.." || exit 1
SCRIPT="$(pwd)/scripts/verify-origin-default.sh"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/verify-origin-test.XXXXXX")"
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

cat > "$STUBS/curl" <<'STUB'
#!/usr/bin/env bash
echo "$*" >> "$ORIGIN_STATE/curl.log"
target="bare"
prev=""
for arg in "$@"; do
    if [ "$prev" = "--resolve" ]; then
        target="${arg%%:*}"
    fi
    prev="$arg"
done
answer="$(grep -m1 "^$target " "$ORIGIN_STATE/answers" | cut -d' ' -f2-)"
[ -n "$answer" ] || answer="000 7"
printf '%s' "${answer% *}"
exit "${answer#* }"
STUB
chmod +x "$STUBS/curl"

run_case() {
    local name="$1"
    shift
    export ORIGIN_STATE="$WORK/$name"
    mkdir -p "$ORIGIN_STATE"
    printf '%s\n' "$@" > "$ORIGIN_STATE/answers"
    PATH="$STUBS:$PATH" bash "$SCRIPT" 192.0.2.10 > "$ORIGIN_STATE/out" 2>&1
    echo $? > "$ORIGIN_STATE/rc"
}

rc_is() { [ "$(cat "$WORK/$1/rc")" = "$2" ]; }
says() { grep -qF -- "$2" "$WORK/$1/out"; }
silent() { ! grep -qF -- "$2" "$WORK/$1/out"; }
called() { grep -qF -- "$2" "$WORK/$1/curl.log"; }

run_case bypass-open \
    "edugames.uz 301 0" \
    "bare 000 35" \
    "nosuch.example 000 35" \
    "admin.edugames.uz 200 0"
check "open SNI bypass: contract holds, exit 0" rc_is bypass-open 0
check "open SNI bypass: reported as INFO with the O-151 text" says bypass-open "INFO  admin SNI: answered HTTP 200 - SNI bypass open until O-151 is answered"
check "open SNI bypass: never reported as a pass or a failure" silent bypass-open "FAIL"
check "no-SNI probe targets the bare IP" called bypass-open "https://192.0.2.10:443/"
check "unknown-SNI probe names nosuch.example" called bypass-open "--resolve nosuch.example:443:192.0.2.10 https://nosuch.example:443/"
check "admin probe sends the admin host as SNI to the origin" called bypass-open "--resolve admin.edugames.uz:443:192.0.2.10 https://admin.edugames.uz:443/"

run_case bypass-redirect \
    "edugames.uz 301 0" \
    "bare 000 35" \
    "nosuch.example 000 35" \
    "admin.edugames.uz 302 0"
check "admin vhost redirecting to its login: still the open bypass" says bypass-redirect "INFO  admin SNI: answered HTTP 302 - SNI bypass open until O-151 is answered"

run_case client-cert-required \
    "edugames.uz 301 0" \
    "bare 000 35" \
    "nosuch.example 000 35" \
    "admin.edugames.uz 400 0"
check "admin vhost demanding a client certificate: exit 0" rc_is client-cert-required 0
check "admin vhost demanding a client certificate: observed status, no O-151 text" says client-cert-required "INFO  admin SNI: answered HTTP 400 (curl exit 0)"

run_case bypass-closed \
    "edugames.uz 301 0" \
    "bare 000 35" \
    "nosuch.example 000 35" \
    "admin.edugames.uz 000 35"
check "closed SNI bypass: exit 0" rc_is bypass-closed 0
check "closed SNI bypass: observed refusal reported as INFO" says bypass-closed "INFO  admin SNI: handshake refused (curl exit 35)"
check "closed SNI bypass: no O-151 text" silent bypass-closed "SNI bypass open"

run_case no-sni-answers \
    "edugames.uz 301 0" \
    "bare 200 0" \
    "nosuch.example 000 35" \
    "admin.edugames.uz 200 0"
check "bare IP answering without SNI: exit 1" rc_is no-sni-answers 1
check "bare IP answering without SNI: named" says no-sni-answers "FAIL  no SNI: answered HTTP 200"

run_case unknown-sni-answers \
    "edugames.uz 301 0" \
    "bare 000 35" \
    "nosuch.example 200 0" \
    "admin.edugames.uz 200 0"
check "unknown SNI answering: exit 1" rc_is unknown-sni-answers 1
check "unknown SNI answering: named" says unknown-sni-answers "FAIL  unknown SNI: answered HTTP 200"

run_case unreachable \
    "edugames.uz 000 7"
check "unreachable origin: exit 2" rc_is unreachable 2
only_control() { [ "$(wc -l < "$WORK/$1/curl.log")" = "1" ]; }
check "unreachable origin: only the control request was sent" only_control unreachable

exit "$fail"
