#!/usr/bin/env bash
# Checks the live Postfix configuration against the committed copies under
# deploy/postfix/ (docs/production-operations.md, "Mail queue and bounce feedback").
#
#     bash scripts/verify-postfix-mail-safety.sh
#
#   settings     every key in deploy/postfix/main.cf.required holds live
#   feedback     the feedback alias map is present and FIRST in virtual_alias_maps
#   transport    both feedback addresses route to the edugames-feedback pipe
#   maps         the committed map sources match the installed ones
#
# Exit 0 = every check holds. Exit 1 = at least one does not. Exit 2 = Postfix or a
# committed file is missing, so nothing was checked.
set -uo pipefail

ROOT="$(cd "$(dirname "${BASH_SOURCE[0]}")/.." && pwd)"
REQUIRED="$ROOT/deploy/postfix/main.cf.required"
POSTCONF_BIN="${POSTCONF_BIN:-/usr/sbin/postconf}"
FEEDBACK_MAP="${FEEDBACK_MAP:-/etc/postfix/edugames_feedback_recipients}"
TRANSPORT_MAP="${TRANSPORT_MAP:-/etc/postfix/transport}"

if [ ! -x "$POSTCONF_BIN" ] || [ ! -f "$REQUIRED" ]; then
    printf 'postfix mail safety: nothing checked (missing %s)\n' "$([ -x "$POSTCONF_BIN" ] || echo "$POSTCONF_BIN"; [ -f "$REQUIRED" ] || echo "$REQUIRED")" >&2
    exit 2
fi

failures=0

note() { printf '  %-5s %s\n' "$1" "$2"; }

printf 'postfix mail safety\n'

while IFS= read -r line; do
    case "$line" in ''|\#*) continue ;; esac
    key="${line%%=*}"
    key="${key// /}"
    want="${line#*= }"
    have="$("$POSTCONF_BIN" -h "$key" 2>/dev/null | tr -d '[:space:]')"

    if [ "$have" = "${want// /}" ]; then
        note ok "$key = $have"
    else
        note FAIL "$key = ${have:-<unset>} (expected $want)"
        failures=$((failures + 1))
    fi
done < "$REQUIRED"

alias_maps="$("$POSTCONF_BIN" -h virtual_alias_maps 2>/dev/null)"
first_map="${alias_maps%%,*}"
first_map="${first_map// /}"

if [ "$first_map" = "hash:$FEEDBACK_MAP" ]; then
    note ok "virtual_alias_maps starts with hash:$FEEDBACK_MAP"
else
    note FAIL "virtual_alias_maps starts with ${first_map:-<unset>} (expected hash:$FEEDBACK_MAP)"
    failures=$((failures + 1))
fi

for address in bounce@edugames.uz fbl@edugames.uz; do
    if grep -qE "^${address}[[:space:]]+edugames-feedback:" "$TRANSPORT_MAP" 2>/dev/null; then
        note ok "$address -> edugames-feedback"
    else
        note FAIL "$address has no edugames-feedback transport in $TRANSPORT_MAP"
        failures=$((failures + 1))
    fi
done

for pair in "$ROOT/deploy/postfix/edugames_feedback_recipients:$FEEDBACK_MAP" "$ROOT/deploy/postfix/transport:$TRANSPORT_MAP"; do
    repo="${pair%%:*}"
    host="${pair##*:}"

    if [ ! -f "$host" ]; then
        note FAIL "$host is missing"
        failures=$((failures + 1))
        continue
    fi

    if diff <(grep -vE '^[[:space:]]*(#|$)' "$repo" | tr -s '[:space:]' ' ') \
            <(grep -vE '^[[:space:]]*(#|$)' "$host" | tr -s '[:space:]' ' ') >/dev/null; then
        note ok "$host matches $(basename "$repo")"
    else
        note FAIL "$host differs from $(basename "$repo")"
        failures=$((failures + 1))
    fi
done

if [ "$failures" -eq 0 ]; then
    printf '\nOK\n'
    exit 0
fi

printf '\n%d check(s) failed\n' "$failures"
exit 1
