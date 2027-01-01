#!/usr/bin/env bash
# Starts a full ci.yml run on main unless this commit already has a green one. A
# full run is known by what it ran, the eighteenth browser shard, because the API
# shows neither the inputs of a run nor what its scope job decided.
#
# environment: SHA GITHUB_REPOSITORY GITHUB_TOKEN
set -u

API="https://api.github.com/repos/${GITHUB_REPOSITORY:-}"
# Both release gates refuse a commit with more than 100 check-runs, and a full run adds 27.
MOST_CHECK_RUNS=70

die() { printf 'ci-night: %s\n' "$1" >&2; exit 1; }

call() {
    printf 'header = "Authorization: Bearer %s"\n' "$GITHUB_TOKEN" \
        | curl -fsS --max-time 20 --config - \
            -H 'Accept: application/vnd.github+json' \
            -H 'X-GitHub-Api-Version: 2022-11-28' "$@"
}

read_with() { python3 -c "
import json, sys
try:
    data = json.load(sys.stdin)
    $1
except (KeyError, TypeError, ValueError):
    sys.exit(1)
"; }

[ -n "${GITHUB_TOKEN:-}" ] || die 'no token'
[ -n "${GITHUB_REPOSITORY:-}" ] || die 'no repository name'
printf '%s' "${SHA:-}" | grep -Eqx '[0-9a-f]{40}' || die 'no commit sha'

runs="$(call "$API/actions/workflows/ci.yml/runs?head_sha=$SHA&status=success&per_page=100" \
    | read_with '[print(run["id"]) for run in data["workflow_runs"] if run["head_branch"] == "main" and run["event"] in ("push", "workflow_dispatch")]')" \
    || die "the runs of $SHA cannot be read"

for run in $runs; do
    shards="$(call "$API/actions/runs/$run/jobs?per_page=100" \
        | read_with 'print(sum(job["name"] == "browser-shard (18)" and job["conclusion"] == "success" for job in data["jobs"]))')" \
        || die "the jobs of run $run cannot be read"
    if [ "$shards" != 0 ]; then
        printf 'ci-night: %s already has the green full run %s\n' "$SHA" "$run"
        exit 0
    fi
done

count="$(call "$API/commits/$SHA/check-runs?per_page=1" | read_with 'print(int(data["total_count"]))')" \
    || die "the check-runs of $SHA cannot be counted"
[ "$count" -le "$MOST_CHECK_RUNS" ] \
    || die "$SHA carries $count check-runs; another full run would pass the 100 a release accepts, so none was started"

call -X POST "$API/actions/workflows/ci.yml/dispatches" -d '{"ref":"main"}' || die 'the full run could not be started'
printf 'ci-night: started a full run on main at %s\n' "$SHA"
