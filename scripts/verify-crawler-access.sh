#!/usr/bin/env sh
# Verify the crawler posture O-47(a) chose: an answer engine that cites a page and
# sends a reader to it is served; an agent that only collects for model training is
# refused (docs/ai/edge-policy.md).
#
#   scripts/verify-crawler-access.sh https://edugames.uz
#
# The rule being checked is a Cloudflare one and lives in no file here, so this is
# the only way the repository can read it back. Run it after every dashboard change
# to that rule, and after a Cloudflare managed-robots change.
#
# The probes send a spoofed user agent, so they prove what an unverified client with
# that name is served. A verified crawler can be allowlisted by IP and answer
# differently; that can only be read in the dashboard.
#
# The live robots.txt is read once, and a served agent fails when the groups that
# name it, or every `User-agent: *` group when none does, hold `Disallow: /`.
#
# It FAILS on Baiduspider and PetalBot while the managed robots block still refuses
# them.

set -eu

HOST="${1:-}"

if [ -z "$HOST" ]; then
    echo "usage: $0 https://<host>" >&2
    exit 2
fi

HOST="${HOST%/}"
FAILURES=0
ROBOTS=''
ROBOTS_READ=0

status_for() {
    curl -s -o /dev/null -m 20 -w '%{http_code}' -A "$1" -- "$HOST/uz" || true
}

expect() {
    AGENT="$1"
    WANT="$2"
    WHY="$3"
    GOT="$(status_for "$AGENT")"

    if [ "$GOT" = "$WANT" ]; then
        echo "  ok    $AGENT -> $GOT ($WHY)"
    else
        echo "  FAIL  $AGENT -> $GOT, expected $WANT ($WHY)"
        FAILURES=$((FAILURES + 1))
    fi
}

fail_robots() {
    echo "  FAIL  robots.txt: $1"
    FAILURES=$((FAILURES + 1))
}

read_robots() {
    if ! ROBOTS="$(curl -fsS -m 20 -- "$HOST/robots.txt")"; then
        fail_robots 'could not be fetched'
    elif [ -z "$(printf '%s' "$ROBOTS" | tr -d '[:space:]')" ]; then
        fail_robots 'empty body'
    elif printf '%s\n' "$ROBOTS" | grep -qiE '<(!doctype|html|head|body)'; then
        fail_robots 'HTML instead of a robots file'
    else
        ROBOTS_READ=1
    fi
}

robots_blocks() {
    printf '%s\n' "$ROBOTS" | awk -v token="$1" '
        function trim(value) {
            gsub(/^[ \t]+|[ \t]+$/, "", value)
            return value
        }
        {
            sub(/^\357\273\277/, "")
            sub(/\r$/, "")
            sub(/#.*/, "")
            colon = index($0, ":")
            if (!colon) next
            key = tolower(trim(substr($0, 1, colon - 1)))
            value = trim(substr($0, colon + 1))
        }
        key == "user-agent" {
            if (!listing) {
                named = 0
                star = 0
                listing = 1
            }
            if (tolower(value) == tolower(token)) {
                named = 1
                found = 1
            }
            if (value == "*") star = 1
            next
        }
        key == "allow" || key == "disallow" {
            listing = 0
            if (key == "disallow" && value == "/") {
                if (named) named_blocked = 1
                if (star) star_blocked = 1
            }
        }
        END { exit !(found ? named_blocked : star_blocked) }
    '
}

served() {
    TOKEN="$1"
    expect "$2" 200 "$3"

    if [ "$ROBOTS_READ" -eq 0 ]; then
        return
    fi

    if robots_blocks "$TOKEN"; then
        echo "  FAIL  $TOKEN is refused by robots.txt"
        FAILURES=$((FAILURES + 1))
    else
        echo "  ok    $TOKEN is allowed by robots.txt"
    fi
}

read_robots

echo "served: cites the page and sends a reader"
served 'Googlebot' 'Googlebot/2.1 (+http://www.google.com/bot.html)' 'search'
served 'OAI-SearchBot' 'Mozilla/5.0 (compatible; OAI-SearchBot/1.0; +https://openai.com/searchbot)' 'answer engine'
served 'PerplexityBot' 'Mozilla/5.0 (compatible; PerplexityBot/1.0; +https://perplexity.ai/perplexitybot)' 'answer engine, lifted by O-47(a)'
served 'Claude-User' 'Mozilla/5.0 (compatible; Claude-User/1.0; +Claude-User@anthropic.com)' 'user-initiated fetch'
served 'Claude-SearchBot' 'Mozilla/5.0 (compatible; Claude-SearchBot/1.0; +Claude-SearchBot@anthropic.com)' 'answer engine'
served 'Baiduspider' 'Mozilla/5.0 (compatible; Baiduspider/2.0; +http://www.baidu.com/search/spider.html)' 'search, lifted by O-47(a) in the managed block'
served 'PetalBot' 'Mozilla/5.0 (compatible; PetalBot;+https://webmaster.petalsearch.com/site/petalbot)' 'search, lifted by O-47(a) in the managed block'

echo "information only: a copied name proves nothing about the real agent"
echo "  info  Perplexity-User -> $(status_for 'Mozilla/5.0 (compatible; Perplexity-User/1.0; +https://perplexity.ai/perplexity-user)')"

echo "refused: collects for training only"
expect 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)' 403 'training crawler'
expect 'Mozilla/5.0 (compatible; ClaudeBot/1.0; +claudebot@anthropic.com)' 403 'training crawler'
expect 'Mozilla/5.0 (compatible; CCBot/2.0; +https://commoncrawl.org/faq/)' 403 'training crawler'

if [ "$FAILURES" -gt 0 ]; then
    echo "$FAILURES check(s) failed" >&2
    exit 1
fi

echo "crawler posture matches O-47(a)"
