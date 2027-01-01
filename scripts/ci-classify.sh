#!/usr/bin/env bash
# The scope job of ci.yml. The classifier and its map are read from the base, so a
# merged change to them is never judged by itself.
#
# environment: TESTED_TREE BASE RUNNER_TEMP; the checkout is what is tested
# prints: what scripts/ci-scope.sh prints
set -u

if [ "${TESTED_TREE:-}" = true ]; then
    exec bash scripts/ci-scope.sh --tested-tree
fi

everything() {
    printf 'ci-classify: %s\n' "$1" >&2
    exec bash scripts/ci-scope.sh --full
}

[ -n "${BASE:-}" ] || everything 'no proved base'

trusted="$(mktemp -d "${RUNNER_TEMP:-${TMPDIR:-/tmp}}/scope.XXXXXX")" || everything 'no temporary directory'
trap 'rm -rf -- "$trusted"' EXIT
for file in ci-scope.sh ci-scope-map.tsv; do
    git show "$BASE:scripts/$file" > "$trusted/$file" 2>/dev/null || everything "scripts/$file is not at the base $BASE"
done

names() { sed 's/=.*//' | paste -sd' ' -; }

answer="$(bash "$trusted/ci-scope.sh" "$BASE" HEAD)" || everything 'the classifier of the base failed'
[ "$(printf '%s\n' "$answer" | names)" = "$(bash scripts/ci-scope.sh --full 2>/dev/null | names)" ] \
    || everything 'the classifier of the base answers in another form'
printf '%s\n' "$answer" | sed -n 's/^browser_matrix=//p' \
    | python3 -c 'import json, sys; sys.exit(not json.load(sys.stdin)["include"])' 2>/dev/null \
    || everything 'the browser machines are unreadable'
printf '%s\n' "$answer"
