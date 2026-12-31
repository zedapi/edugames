#!/usr/bin/env bash
# Verifies that the CI check-runs for a sha already exist and all passed, so the
# release gate reads the run CI produced instead of producing a second one. The
# semantics mirror require_successful_ci in deploy/release.sh, which stays a
# standalone second gate on the host; the two must be changed together.
#
# usage: scripts/verify-check-runs.sh <sha>
set -u

REQUIRED_CHECKS='deploy-artefacts checks browser tests'

die() {
    printf 'verify-check-runs: %s\n' "$1" >&2
    exit 1
}

sha="${1:-}"
[ $# -eq 1 ] || die "usage: scripts/verify-check-runs.sh <sha>"
[ -n "$sha" ] || die "no sha given"

case "$sha" in
    *[!0-9a-fA-F]*) die "'$sha' is not a commit sha" ;;
esac
[ "${#sha}" -ge 7 ] || die "'$sha' is too short to be a commit sha"

command -v python3 >/dev/null 2>&1 || die "no python3 on PATH; the check-runs page cannot be read"
command -v curl >/dev/null 2>&1 || die "no curl on PATH; the check-runs page cannot be read"

github_auth() {
    local token="${RELEASE_GITHUB_TOKEN:-${GITHUB_TOKEN:-}}"
    [ -n "$token" ] || return 0
    token="${token//\\/\\\\}"
    printf 'header = "Authorization: Bearer %s"\n' "${token//\"/\\\"}"
}

args=(-fsS --max-time 20 --config -
    -H "Accept: application/vnd.github+json"
    -H "X-GitHub-Api-Version: 2022-11-28")

body="$(github_auth | curl "${args[@]}" "https://api.github.com/repos/zedapi/edugames/commits/${sha}/check-runs?per_page=100")" \
    || die "cannot read CI check-runs for $sha"

verdict="$(printf '%s' "$body" | REQUIRED_CHECKS="$REQUIRED_CHECKS" python3 -c '
import json, os, sys
required = tuple(os.environ["REQUIRED_CHECKS"].split())
def fail(message):
    print(message)
    sys.exit(1)
try:
    data = json.load(sys.stdin)
except json.JSONDecodeError:
    fail("CI response is not JSON")
if not isinstance(data, dict):
    fail("CI response is not JSON")
runs = data.get("check_runs")
if not isinstance(runs, list):
    fail("CI response has no check_runs")
total = data.get("total_count")
if not isinstance(total, int) or total != len(runs):
    fail("CI check-runs page is incomplete")
def suite(run):
    try:
        return int(run["check_suite"]["id"])
    except (KeyError, TypeError, ValueError):
        fail("CI check-run has no numeric check suite id")
# A pull request run tests a merge with a base nobody proved, and its checks land on
# the head commit. Its scope job carries a mark, and one workflow run is one suite.
pull_requests = {suite(run) for run in runs if "scope (" in str(run.get("name"))}
best = {}
for run in runs:
    name = run.get("name")
    if name not in required or suite(run) in pull_requests:
        continue
    try:
        rid = int(run["id"])
    except (KeyError, TypeError, ValueError):
        fail("CI check-run id is not numeric")
    prev = best.get(name)
    if prev is None or rid > prev[0]:
        best[name] = (rid, run.get("status"), run.get("conclusion"))
if pull_requests and not best:
    fail("only a pull request run exists for this commit; CI must run on the commit itself")
missing = [name for name in required if name not in best]
if missing:
    fail("CI has no check-run for " + ", ".join(missing))
for name in required:
    _rid, status, conclusion = best[name]
    if status != "completed" or conclusion != "success":
        fail("CI " + name + " is " + str(status) + "/" + str(conclusion))
')" || die "refusing $sha: ${verdict:-unreadable CI}"

printf 'verify-check-runs: %s has a successful check-run for %s\n' "$sha" "$REQUIRED_CHECKS"
