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
# It FAILS today, by design, on PerplexityBot (the edge rule) and on Baiduspider and
# PetalBot (the managed robots block): O-47(a) is answered and neither dashboard lift
# has been made yet, so those three failures are the pending action, not a regression.

set -eu

HOST="${1:-}"

if [ -z "$HOST" ]; then
    echo "usage: $0 https://<host>" >&2
    exit 2
fi

HOST="${HOST%/}"
FAILURES=0

status_for() {
    curl -s -o /dev/null -m 20 -w '%{http_code}' -A "$1" -- "$HOST/uz"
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

echo "served: cites the page and sends a reader"
expect 'Googlebot/2.1 (+http://www.google.com/bot.html)' 200 'search'
expect 'Mozilla/5.0 (compatible; OAI-SearchBot/1.0; +https://openai.com/searchbot)' 200 'answer engine'
expect 'Mozilla/5.0 (compatible; PerplexityBot/1.0; +https://perplexity.ai/perplexitybot)' 200 'answer engine, lifted by O-47(a)'
expect 'Mozilla/5.0 (compatible; Claude-User/1.0; +Claude-User@anthropic.com)' 200 'user-initiated fetch'
expect 'Mozilla/5.0 (compatible; Baiduspider/2.0; +http://www.baidu.com/search/spider.html)' 200 'search, lifted by O-47(a) in the managed block'
expect 'Mozilla/5.0 (compatible; PetalBot;+https://webmaster.petalsearch.com/site/petalbot)' 200 'search, lifted by O-47(a) in the managed block'

echo "refused: collects for training only"
expect 'Mozilla/5.0 AppleWebKit/537.36 (KHTML, like Gecko; compatible; GPTBot/1.2; +https://openai.com/gptbot)' 403 'training crawler'
expect 'Mozilla/5.0 (compatible; ClaudeBot/1.0; +claudebot@anthropic.com)' 403 'training crawler'
expect 'Mozilla/5.0 (compatible; CCBot/2.0; +https://commoncrawl.org/faq/)' 403 'training crawler'

if [ "$FAILURES" -gt 0 ]; then
    echo "$FAILURES check(s) failed" >&2
    exit 1
fi

echo "crawler posture matches O-47(a)"
