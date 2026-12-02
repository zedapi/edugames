#!/usr/bin/env bash
# Fixture test for deploy/postfix/expire-auth-codes.sh (EG-MAIL-02 R9).
#
#     bash deploy/postfix/expire-auth-codes.test.sh
#
# Runs the real script against a queue listing and a fake `postcat`, so nothing
# touches the live Postfix spool and no delete is ever issued.
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/../.." && pwd)"
SCRIPT="$ROOT/deploy/postfix/expire-auth-codes.sh"
WORK="$(mktemp -d)"
trap 'rm -rf "$WORK"' EXIT

NOW="$(date +%s)"
PAST="$((NOW - 600))"
FUTURE="$((NOW + 600))"

cat > "$WORK/queue.json" <<JSON
{"queue_name":"deferred","queue_id":"expired-auth-code","sender":"bounce@edugames.uz"}
{"queue_name":"active","queue_id":"active-auth-code","sender":"bounce@edugames.uz"}
{"queue_name":"deferred","queue_id":"live-auth-code","sender":"bounce@edugames.uz"}
{"queue_name":"deferred","queue_id":"transactional","sender":"bounce@edugames.uz"}
{"queue_name":"deferred","queue_id":"no-headers","sender":"bounce@edugames.uz"}
{"queue_name":"hold","queue_id":"held-auth-code","sender":"bounce@edugames.uz"}
{"queue_name":"deferred","queue_id":"requeued-auth-code","sender":"bounce@edugames.uz"}
{"queue_name":"deferred","queue_id":"foreign-auth-code","sender":"attacker@example.com"}
JSON

cat > "$WORK/postcat" <<POSTCAT
#!/usr/bin/env bash
case "\${2:-}" in
  expired-auth-code) printf 'X-EG-Mail-Type: auth-code\nX-EG-Expires-At: $PAST\n' ;;
  active-auth-code)  printf 'X-EG-Mail-Type: auth-code\nX-EG-Expires-At: $PAST\n' ;;
  held-auth-code)    printf 'X-EG-Mail-Type: auth-code\nX-EG-Expires-At: $PAST\n' ;;
  live-auth-code)    printf 'X-EG-Mail-Type: auth-code\nX-EG-Expires-At: $FUTURE\n' ;;
  transactional)     printf 'X-EG-Mail-Type: transactional\nX-EG-Expires-At: $PAST\n' ;;
  foreign-auth-code) printf 'X-EG-Mail-Type: auth-code\nX-EG-Expires-At: $PAST\n' ;;
  requeued-auth-code)
    # The queue moves between the decision and the delete: the second read of
    # this id answers for a different message.
    if [ -f "$WORK/requeued.seen" ]; then
      printf 'X-EG-Mail-Type: transactional\nX-EG-Expires-At: $PAST\n'
    else
      : > "$WORK/requeued.seen"
      printf 'X-EG-Mail-Type: auth-code\nX-EG-Expires-At: $PAST\n'
    fi
    ;;
  *) printf '' ;;
esac
POSTCAT
chmod +x "$WORK/postcat"

output="$(POSTCAT_BIN="$WORK/postcat" bash "$SCRIPT" --dry-run --queue-json="$WORK/queue.json")"
failures=0

expect_listed() {
    if printf '%s\n' "$output" | grep -q "^would delete $1$"; then
        printf '  ok    %s is deleted\n' "$1"
    else
        printf '  FAIL  %s should be deleted\n' "$1"
        failures=$((failures + 1))
    fi
}

expect_kept() {
    if printf '%s\n' "$output" | grep -q "^would delete $1$"; then
        printf '  FAIL  %s must be kept (%s)\n' "$1" "$2"
        failures=$((failures + 1))
    else
        printf '  ok    %s is kept (%s)\n' "$1" "$2"
    fi
}

printf 'expire-auth-codes\n'
expect_listed expired-auth-code
expect_listed active-auth-code
expect_kept live-auth-code "its code has not expired yet"
expect_kept transactional "it is not auth-code mail"
expect_kept no-headers "it carries no mail-type header"
expect_kept held-auth-code "a held message is neither deferred nor active"
expect_kept requeued-auth-code "its headers changed before the delete"
expect_kept foreign-auth-code "its sender is not ours"

if [ "$failures" -eq 0 ]; then
    printf '\nOK\n'
    exit 0
fi

printf '\n%d check(s) failed\n' "$failures"
exit 1
