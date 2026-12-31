#!/usr/bin/env bash
# Names the commit a push or a dispatched CI run may be compared with. Skipping a
# gate relative to a base is sound only when that base was proved itself: a red
# merge followed by a cheap green one would otherwise release the red one. So the
# answer is empty, which is a full run, unless the base's own checks are green now.
#
# environment: EVENT_NAME REF SHA INPUT_BASE GITHUB_REPOSITORY GITHUB_TOKEN
# prints: base=, tested_tree=
set -u

HERE="$(cd "$(dirname "$0")" && pwd)"
API="https://api.github.com/repos/${GITHUB_REPOSITORY:-}"

answer() {
    printf 'base=%s\n' "$1"
    printf 'tested_tree=%s\n' "$2"
    printf 'ci-base: %s\n' "$3" >&2
    exit 0
}

everything() { answer '' false "nothing to compare with, so everything runs: $1"; }

is_sha() { printf '%s' "$1" | grep -Eqx '[0-9a-f]{40}'; }

read_api() {
    printf 'header = "Authorization: Bearer %s"\n' "$GITHUB_TOKEN" \
        | curl -fsS --max-time 20 --config - \
            -H 'Accept: application/vnd.github+json' \
            -H 'X-GitHub-Api-Version: 2022-11-28' "$API/$1"
}

CI_JOBS='deploy-artefacts|checks|proved-base|scope( .*)?|browser(-shard .*)?|tests(-shard .*)?'

# `browser` and `tests` have no check-run until their shards end, so a second run
# still under way on a green commit is visible only in its unfinished jobs.
judge() {
    read_api "commits/$1/check-runs?per_page=100" | PROOF="$2" CI_JOBS="$CI_JOBS" python3 -c '
import json, os, re, sys
def suite(run):
    return int(run["check_suite"]["id"])
try:
    data = json.load(sys.stdin)
    runs = data["check_runs"]
    if data["total_count"] != len(runs):
        sys.exit(1)
    head = os.environ["PROOF"] == "head"
    left_out = {suite(run) for run in runs if "scope (" in run["name"] and not (head and run["name"] == "scope (pull request)")}
    runs = [run for run in runs if re.fullmatch(os.environ["CI_JOBS"], run["name"]) and suite(run) not in left_out]
    newest = {run["name"]: run for run in sorted(runs, key=lambda run: int(run["id"]))}
    if any(run["status"] != "completed" for run in runs):
        sys.exit(1)
    if any(run["conclusion"] not in ("success", "skipped") for run in (runs if head else newest.values())):
        sys.exit(1)
    if any(newest[name]["conclusion"] != "success" for name in ("deploy-artefacts", "checks", "browser", "tests")):
        sys.exit(1)
except (KeyError, TypeError, ValueError):
    sys.exit(1)
'
}

# A base is proved by runs on the commit itself, as both release gates read them.
is_proved() { bash "$HERE/verify-check-runs.sh" "$1" >&2 && judge "$1" base; }

# A pull request head is proved by its runs into main; a run into another branch
# tested another merge. Runs older than the mark have a plain `scope`.
is_tested_head() { judge "$1" head; }

# Both gates believe the newest check-run, so a cheap second run on a commit that a
# fuller run found red would turn it green without running what failed.
never_red() {
    read_api "commits/$1/check-runs?filter=all&per_page=100" | CI_JOBS="$CI_JOBS" python3 -c '
import json, os, re, sys
try:
    data = json.load(sys.stdin)
    runs = data["check_runs"]
    if data["total_count"] != len(runs):
        sys.exit(1)
    for run in runs:
        if re.fullmatch(os.environ["CI_JOBS"], run["name"]) and run["status"] == "completed" \
                and run["conclusion"] not in ("success", "skipped"):
            sys.exit(1)
except (KeyError, TypeError, ValueError):
    sys.exit(1)
'
}

command -v python3 >/dev/null 2>&1 || everything 'no python3 on PATH'
command -v curl >/dev/null 2>&1 || everything 'no curl on PATH'
[ -n "${GITHUB_TOKEN:-}" ] || everything 'no token to read the checks with'
[ -n "${GITHUB_REPOSITORY:-}" ] || everything 'no repository name'
sha="$(git rev-parse --verify --quiet "${SHA:-none}^{commit}")" || everything 'the tested commit is not in this clone'

never_red "$sha" || everything "an earlier run of $sha was red, or its checks cannot be read"

case "${EVENT_NAME:-}" in
    workflow_dispatch)
        [ -n "${INPUT_BASE:-}" ] || everything 'no base was given'
        is_sha "$INPUT_BASE" || everything 'the given base is not a full commit sha'
        git rev-parse --verify --quiet "$INPUT_BASE^{commit}" >/dev/null || everything "the given base $INPUT_BASE is not in this clone"
        git merge-base --is-ancestor "$INPUT_BASE" "$sha" || everything "the given base $INPUT_BASE is not an ancestor of $sha"
        is_proved "$INPUT_BASE" || everything "the checks of the given base $INPUT_BASE are not green"
        answer "$INPUT_BASE" false "compared with the given base $INPUT_BASE"
        ;;
    push) ;;
    *) everything "the event is ${EVENT_NAME:-unknown}" ;;
esac

[ "${REF:-}" = refs/heads/main ] || everything "a push to ${REF:-nowhere}, not to main"
parent="$(git rev-parse --verify --quiet "$sha^1")" || everything 'the pushed commit has no first parent'
is_proved "$parent" || everything "the checks of the first parent $parent are not green"

pulls="$(read_api "commits/$sha/pulls?per_page=100")" || everything "the pull request of $sha cannot be read"
head="$(printf '%s' "$pulls" | SHA="$sha" REPOSITORY="$GITHUB_REPOSITORY" python3 -c '
import json, os, sys
repository = os.environ["REPOSITORY"]
try:
    pulls = json.load(sys.stdin)
    if not isinstance(pulls, list):
        sys.exit(1)
    for pull in pulls:
        if not pull["merged_at"] or pull["merge_commit_sha"] != os.environ["SHA"]:
            continue
        if pull["base"]["ref"] != "main" or pull["base"]["repo"]["full_name"] != repository:
            continue
        # A deleted fork leaves no repository here, which is not this repository either.
        if (pull["head"]["repo"] or {}).get("full_name") != repository:
            continue
        print(pull["head"]["sha"])
        break
except (KeyError, TypeError, ValueError, AttributeError):
    sys.exit(1)
')" || everything "the pull request of $sha has an unreadable answer"

compared() { answer "$parent" false "compared with the first parent $parent: $1"; }

[ -n "$head" ] || compared 'no merged pull request of this repository made this commit'
is_sha "$head" || everything "the pull request of $sha names no head commit"
git cat-file -e "$head^{commit}" 2>/dev/null \
    || git fetch --quiet --no-tags origin "$head" 2>/dev/null \
    || compared "the pull request head $head cannot be fetched"
# With the parent inside the head, what the pull request run merged was the head itself.
git merge-base --is-ancestor "$parent" "$head" 2>/dev/null || compared "the pull request head $head did not hold the first parent"
[ "$(git rev-parse "$head^{tree}")" = "$(git rev-parse "$sha^{tree}")" ] || compared "the pull request head $head has other files"
is_tested_head "$head" || compared "the checks of the pull request head $head are not green"
answer "$parent" true "the same files are green on the pull request head $head"
