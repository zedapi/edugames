#!/usr/bin/env bash
set -u

usage() {
    cat <<'USAGE'
usage: scripts/verify-legacy-paths.sh <base-url> [--host=<name>]

Requests every legacy app path deploy/nginx/legacy-paths.conf and
legacy-admin-host.conf (production only) answer and checks
the status and the Location path. <base-url> is the origin to ask; --host sends
that Host header instead of the URL's own (a throwaway nginx on 127.0.0.1).

Exit 0 = every path answers as expected. Exit 1 = at least one does not.
Exit 2 = the check could not run.
USAGE
}

BASE=""
HOST=""
for arg in "$@"; do
    case "$arg" in
        --host=*) HOST="${arg#--host=}" ;;
        -h|--help) usage; exit 0 ;;
        http://*|https://*) BASE="${arg%/}" ;;
        *) usage >&2; exit 2 ;;
    esac
done
[ -n "$BASE" ] || { usage >&2; exit 2; }
command -v curl >/dev/null 2>&1 || { echo "curl not on PATH" >&2; exit 2; }

CASES='
/subjects 301 /uz/games/tug-of-war?tab=me
/subjects/7187 301 /uz/games/tug-of-war?tab=me
/subjects/edit?id=7342 301 /uz/games/tug-of-war?tab=me
/questions/new?subject_id=7106 301 /uz/games/tug-of-war?tab=me
/questions/edit?id=31966 301 /uz/games/tug-of-war?tab=me
/create/crossword 301 /uz/materials/crossword/create
/create/worksheet 301 /uz/materials/worksheet/create
/create/topic 301 /uz/materials/topic/create
/create/topic/result?id=X 301 /uz/materials/saved
/saved 301 /uz/materials/saved
/saved/crossword 301 /uz/materials/saved
/purchase 301 /uz/pricing
/purchase/click-card 301 /uz/pricing
/settings 301 /uz/profile
/settings/country 301 /uz/profile
/settings/country-prompt/snooze 204 -
/login-logs 301 /uz/profile
/logout 301 /uz
/notifications/460-global-pay 301 /uz/notifications
/online-quiz 301 /uz/games/online-quiz
/online-quiz/71 301 /uz/games/online-quiz
/game-online 301 /uz/games/online
/tickets 301 /uz/games/tickets?tab=me
/ticket/someone/ai-tools 301 /uz/games/tickets
/quiz 301 /uz/games/jeopardy?tab=me
/quiz/87 301 /uz/games/jeopardy?tab=me
/quiz/edit?id=88 301 /uz/games/jeopardy?tab=me
/quiz/someone/1 301 /uz/games/jeopardy
/true-false 301 /uz/games/true-false?tab=me
/true-false/158 301 /uz/games/true-false?tab=me
/true-false/someone/adabiyot 301 /uz/games/true-false
/find-pair 301 /uz/games/match-pairs?tab=me
/find-pair/67 301 /uz/games/match-pairs?tab=me
/find-pair/someone/stress 301 /uz/games/match-pairs
/grouping-tasks 301 /uz/games/grouping?tab=me
/group/someone 301 /uz/games/grouping
/wheel/someone 301 /uz/games/baraban
/videolar/arqon-tortish-demo 301 /uz/videos
/admin/users 301 https://admin.edugames.uz/
/game/memory-racing/ 302 /uz/games
/game/routing-algorithm/ 302 /uz/games
/game/arqon/script.js 200 -
/game/assets/js/script.js 200 -
/game/en/i18n.js 200 -
/game/arqon/style.css 200 -
/game/assets/css/style.css 200 -
/api/free_game_analytics.php 204 -
'

FAILURES=0
CHECKED=0
echo "legacy app paths ($BASE${HOST:+, Host: $HOST})"
while read -r path want_status want_location; do
    [ -n "$path" ] || continue
    CHECKED=$((CHECKED + 1))
    args=(-s -o /dev/null --max-time 15 -w '%{http_code} %{redirect_url}')
    [ -z "$HOST" ] || args+=(-H "Host: $HOST")
    read -r got_status got_location < <(curl "${args[@]}" "$BASE$path" 2>/dev/null || echo "000 -")
    got_location="${got_location:--}"
    case "$want_location" in
        http://*|https://*) ;;
        *) [ "$got_location" = "-" ] || got_location="/${got_location#*://*/}" ;;
    esac
    if [ "$got_status" = "$want_status" ] && [ "$got_location" = "$want_location" ]; then
        echo "  ok    $path -> $got_status $got_location"
    else
        echo "  FAIL  $path -> $got_status $got_location (want $want_status $want_location)"
        FAILURES=$((FAILURES + 1))
    fi
done <<< "$CASES"

echo
if [ "$FAILURES" -gt 0 ]; then
    echo "$FAILURES of $CHECKED legacy path(s) failed."
    exit 1
fi
echo "All $CHECKED legacy paths answer as expected."
