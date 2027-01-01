#!/usr/bin/env bash
# Cases for scripts/verify-check-runs.sh. A curl stub on PATH answers from a
# fixture file, so no case reaches the network.
set -u

cd "$(dirname "$0")/.." || exit 1
SCRIPT="$(pwd)/scripts/verify-check-runs.sh"
WORK="$(mktemp -d "${TMPDIR:-/tmp}/verify-check-runs-test.XXXXXX")"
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
printf '%s\n' "$@" > "$CHECK_RUNS_BODY.argv"
cat > "$CHECK_RUNS_BODY.stdin"
[ -s "$CHECK_RUNS_BODY" ] || exit 22
cat "$CHECK_RUNS_BODY"
STUB
chmod +x "$STUBS/curl"

SHA=1111111111111111111111111111111111111111

run_case() {
    local name="$1" body="$2"
    shift 2
    local dir="$WORK/$name"
    mkdir -p "$dir"
    printf '%s' "$body" > "$dir/body"
    CHECK_RUNS_BODY="$dir/body" PATH="$STUBS:$PATH" bash "$SCRIPT" "$@" > "$dir/out" 2>&1 < /dev/null
    echo $? > "$dir/rc"
}

rc_is() { [ "$(cat "$WORK/$1/rc")" = "$2" ]; }
says() { grep -qF -- "$2" "$WORK/$1/out"; }

page() {
    # $1 total_count, $2.. literal check-run objects
    local total="$1"
    shift
    local joined=""
    local run
    for run in "$@"; do
        [ -z "$joined" ] && joined="$run" || joined="$joined,$run"
    done
    printf '{"total_count":%s,"check_runs":[%s]}' "$total" "$joined"
}

cr() { printf '{"id":%s,"name":"%s","status":"%s","conclusion":%s,"check_suite":{"id":%s}}' "$1" "$2" "$3" "$4" "${5:-7}"; }

# One workflow run: a scope name, the first id, the suite, and the conclusion of each of the four.
workflow_run() {
    local scope="$1" id="$2" suite="$3" name
    cr "$id" "$scope" completed '"success"' "$suite"
    shift 3
    for name in deploy-artefacts checks browser tests; do
        id=$((id + 1))
        printf ','
        cr "$id" "$name" completed "\"$1\"" "$suite"
        shift
    done
}

GREEN4="$(page 4 \
    "$(cr 11 deploy-artefacts completed '"success"')" \
    "$(cr 12 checks completed '"success"')" \
    "$(cr 13 browser completed '"success"')" \
    "$(cr 14 tests completed '"success"')")"

run_case green "$GREEN4" "$SHA"
check "four successful check-runs: exit 0" rc_is green 0
check "four successful check-runs: reported" says green "has a successful check-run"

unset RELEASE_GITHUB_TOKEN GITHUB_TOKEN
run_case anonymous "$GREEN4" "$SHA"
check "no token: exit 0" rc_is anonymous 0
check "no token: curl is given no header" test ! -s "$WORK/anonymous/body.stdin"
export GITHUB_TOKEN=fixture-runner-token
run_case runner-token "$GREEN4" "$SHA"
check "GITHUB_TOKEN: exit 0" rc_is runner-token 0
check "GITHUB_TOKEN: curl reads it from standard input" grep -qxF 'header = "Authorization: Bearer fixture-runner-token"' "$WORK/runner-token/body.stdin"
check "GITHUB_TOKEN: it is not an argument" test -z "$(grep -F fixture-runner "$WORK/runner-token/body.argv")"
export RELEASE_GITHUB_TOKEN='fixture-release"tok\en'
run_case release-token "$GREEN4" "$SHA"
check "RELEASE_GITHUB_TOKEN: exit 0" rc_is release-token 0
check "RELEASE_GITHUB_TOKEN: it wins and is quoted for curl" grep -qxF 'header = "Authorization: Bearer fixture-release\"tok\\en"' "$WORK/release-token/body.stdin"
check "RELEASE_GITHUB_TOKEN: it is not an argument" test -z "$(grep -F fixture- "$WORK/release-token/body.argv")"
unset RELEASE_GITHUB_TOKEN GITHUB_TOKEN

run_case superseded "$(page 5 \
    "$(cr 11 deploy-artefacts completed '"success"')" \
    "$(cr 12 checks completed '"success"')" \
    "$(cr 13 browser completed '"success"')" \
    "$(cr 9 tests completed '"failure"')" \
    "$(cr 20 tests completed '"success"')")" "$SHA"
check "a re-run supersedes the older failure: exit 0" rc_is superseded 0

run_case stale-rerun "$(page 5 \
    "$(cr 11 deploy-artefacts completed '"success"')" \
    "$(cr 12 checks completed '"success"')" \
    "$(cr 13 browser completed '"success"')" \
    "$(cr 9 tests completed '"success"')" \
    "$(cr 20 tests completed '"failure"')")" "$SHA"
check "the newest check-run decides: exit 1" rc_is stale-rerun 1
check "the newest check-run decides: named" says stale-rerun "CI tests is completed/failure"

run_case missing-check "$(page 3 \
    "$(cr 11 deploy-artefacts completed '"success"')" \
    "$(cr 12 checks completed '"success"')" \
    "$(cr 13 browser completed '"success"')")" "$SHA"
check "a missing check: exit 1" rc_is missing-check 1
check "a missing check: named" says missing-check "CI has no check-run for tests"

run_case failed-check "$(page 4 \
    "$(cr 11 deploy-artefacts completed '"success"')" \
    "$(cr 12 checks completed '"failure"')" \
    "$(cr 13 browser completed '"success"')" \
    "$(cr 14 tests completed '"success"')")" "$SHA"
check "a completed/failure check: exit 1" rc_is failed-check 1
check "a completed/failure check: named with its conclusion" says failed-check "CI checks is completed/failure"

run_case running-check "$(page 4 \
    "$(cr 11 deploy-artefacts completed '"success"')" \
    "$(cr 12 checks completed '"success"')" \
    "$(cr 13 browser in_progress 'null')" \
    "$(cr 14 tests completed '"success"')")" "$SHA"
check "an in_progress check: exit 1" rc_is running-check 1
check "an in_progress check: named with its status" says running-check "CI browser is in_progress/None"

run_case skipped-check "$(page 4 \
    "$(cr 11 deploy-artefacts completed '"success"')" \
    "$(cr 12 checks completed '"success"')" \
    "$(cr 13 browser completed '"skipped"')" \
    "$(cr 14 tests completed '"success"')")" "$SHA"
check "a completed/skipped check: exit 1" rc_is skipped-check 1
check "a completed/skipped check: named" says skipped-check "CI browser is completed/skipped"

run_case short-page "$(page 9 \
    "$(cr 11 deploy-artefacts completed '"success"')" \
    "$(cr 12 checks completed '"success"')" \
    "$(cr 13 browser completed '"success"')" \
    "$(cr 14 tests completed '"success"')")" "$SHA"
check "total_count beyond the page: exit 1" rc_is short-page 1
check "total_count beyond the page: named" says short-page "CI check-runs page is incomplete"

run_case no-total "$(printf '{"check_runs":[%s]}' "$(cr 11 tests completed '"success"')")" "$SHA"
check "a page with no total_count: exit 1" rc_is no-total 1

run_case non-numeric-id "$(page 4 \
    "$(cr 11 deploy-artefacts completed '"success"')" \
    "$(cr 12 checks completed '"success"')" \
    "$(cr 13 browser completed '"success"')" \
    "$(printf '{"id":"not-a-number","name":"tests","status":"completed","conclusion":"success","check_suite":{"id":7}}')")" "$SHA"
check "a non-numeric check-run id: exit 1" rc_is non-numeric-id 1
check "a non-numeric check-run id: named" says non-numeric-id "CI check-run id is not numeric"

run_case pull-request-only "$(page 5 "$(workflow_run 'scope (pull request)' 10 8 success success success success)")" "$SHA"
check "only a green pull request run: exit 1" rc_is pull-request-only 1
check "only a green pull request run: named" says pull-request-only "only a pull request run exists for this commit; CI must run on the commit itself"

run_case hidden-red "$(page 10 "$(workflow_run scope 10 7 success success failure success)" \
    "$(workflow_run 'scope (pull request)' 20 8 success success success success)")" "$SHA"
check "a red run hidden by a newer green pull request run: exit 1" rc_is hidden-red 1
check "a red run hidden by a newer green pull request run: named" says hidden-red "CI browser is completed/failure"

run_case outsider "$(page 15 "$(workflow_run scope 10 7 success success success success)" \
    "$(workflow_run 'scope (pull request)' 20 8 success failure success success)" \
    "$(workflow_run 'scope (another branch)' 30 9 failure success success failure)")" "$SHA"
check "a green run and newer red pull request runs: exit 0" rc_is outsider 0

run_case before-the-mark "$(page 5 "$(workflow_run scope 10 7 success success success success)")" "$SHA"
check "a run without a mark counts as before: exit 0" rc_is before-the-mark 0

for suite in null '"none"'; do
    run_case no-suite "$(page 4 \
        "$(cr 11 deploy-artefacts completed '"success"')" \
        "$(cr 12 checks completed '"success"')" \
        "$(cr 13 browser completed '"success"')" \
        "$(cr 14 tests completed '"success"' "$suite")")" "$SHA"
    check "a check suite id of $suite: exit 1" rc_is no-suite 1
    check "a check suite id of $suite: named" says no-suite "CI check-run has no numeric check suite id"
done
run_case no-suite-at-all "$(page 1 '{"id":11,"name":"tests","status":"completed","conclusion":"success"}')" "$SHA"
check "a check-run without a check suite: named" says no-suite-at-all "CI check-run has no numeric check suite id"

run_case malformed '{"total_count": 4, "check_runs": [' "$SHA"
check "malformed JSON: exit 1" rc_is malformed 1
check "malformed JSON: named" says malformed "CI response is not JSON"

run_case not-an-object '"ok"' "$SHA"
check "a JSON scalar instead of a page: exit 1" rc_is not-an-object 1

run_case no-check-runs '{"total_count":0}' "$SHA"
check "a page with no check_runs array: exit 1" rc_is no-check-runs 1
check "a page with no check_runs array: named" says no-check-runs "CI response has no check_runs"

run_case unreachable '' "$SHA"
check "curl cannot read the page: exit 1" rc_is unreachable 1
check "curl cannot read the page: named" says unreachable "cannot read CI check-runs for $SHA"

run_case no-sha "$GREEN4"
check "no sha argument: exit 1" rc_is no-sha 1

run_case bad-sha "$GREEN4" 'not a sha'
check "a non-hex sha: exit 1" rc_is bad-sha 1
check "a non-hex sha: named" says bad-sha "is not a commit sha"

exit "$fail"
