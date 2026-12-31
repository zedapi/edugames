#!/usr/bin/env bash
# Runs the browser specs scripts/ci-scope.sh chose, in one Playwright project.
# Playwright takes several file filters and passes when only some of them match, so
# every spec must first show at least one case of its own.
#
# usage: scripts/ci-browser-specs.sh <project> <spec>...   (paths under tests/browser/)
set -eu

die() { printf 'ci-browser-specs: %s\n' "$1" >&2; exit 1; }

cd "$(dirname "$0")/.."

project="${1:-}"
[ $# -lt 1 ] || shift
options=()
case "$project" in
    chromium) ;;
    webkit|grouping-webkit|grouping-firefox) options=(--fully-parallel --workers=2) ;;
    *) die "unknown Playwright project '$project'" ;;
esac
[ $# -gt 0 ] || die 'no spec was chosen'

files=()
for spec in "$@"; do
    printf '%s' "$spec" | grep -Eqx '([a-z0-9-]+/)?[A-Za-z0-9-]+\.spec\.m?js' || die "'$spec' is not a spec name"
    [ -f "tests/browser/$spec" ] || die "tests/browser/$spec does not exist"
    npx playwright test --config=tests/browser/playwright.config.js --project="$project" --list "tests/browser/$spec" >/dev/null \
        || die "$project has no case in tests/browser/$spec"
    files+=("tests/browser/$spec")
done

exec npx playwright test --config=tests/browser/playwright.config.js --project="$project" ${options[@]+"${options[@]}"} "${files[@]}"
