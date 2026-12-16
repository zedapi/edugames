#!/usr/bin/env bash
# Runs the .github/workflows/ci.yml gate sequence on this machine. The same jobs also
# run in GitHub Actions; use this script to reproduce CI locally before pushing.
set -u

root="$(cd "$(dirname "$0")/.." && pwd)"
cd "$root" || exit 1

base="origin/main"
quick=0
scope=0
scope_class=""
skip_suites=0
skip_analysis=0

for arg in "$@"; do
  case "$arg" in
    --base=*) base="${arg#--base=}" ;;
    --quick) quick=1 ;;
    --scope) scope=1 ;;
    -h|--help)
      echo "usage: bash scripts/ci-local.sh [--base=<git-ref>] [--quick] [--scope]"
      echo "  --base   ref the secret-scan range compares against (default origin/main)"
      echo "  --quick  skip the browser suite, the PHP suite, the build and the dependency audits"
      echo "  --scope  skip exactly what CI skips for this diff's class (scripts/ci-scope.sh)"
      exit 0
      ;;
    *) echo "unknown argument: $arg" >&2; exit 2 ;;
  esac
done

logs="$(mktemp -d "${TMPDIR:-/tmp}/ci-local.XXXXXX")"
names=()
states=()
notes=()
failed=0
skipped=0

record() {
  names+=("$1")
  states+=("$2")
  notes+=("${3:-}")
}

run() {
  local name="$1"
  shift
  local log="$logs/$(echo "$name" | tr -c '[:alnum:]' '-').log"

  printf '%-34s' "$name"
  "$@" >"$log" 2>&1
  local code=$?

  if [ $code -eq 0 ]; then
    printf 'PASS\n'
    record "$name" PASS
  else
    printf 'FAIL (exit %d)\n' "$code"
    record "$name" FAIL "$log"
    failed=$((failed + 1))
    tail -12 "$log" | sed 's/^/    | /'
  fi
}

skip() {
  printf '%-34s' "$1"
  printf 'SKIP (%s)\n' "$2"
  record "$1" SKIP "$2"
  skipped=$((skipped + 1))
}

# The two scope-aware wrappers: a skipped gate is recorded as a skip, never as a
# pass, so the summary's "skipped and therefore unproven" line stays true.
suite() {
  if [ $skip_suites -eq 1 ]; then skip "$1" "scope: $scope_class"; else run "$@"; fi
}

analysis() {
  if [ $skip_analysis -eq 1 ]; then skip "$1" "scope: $scope_class"; else run "$@"; fi
}

echo "CI gates, local run"
echo "repo:  $root"
echo "base:  $base"
echo "logs:  $logs"
echo

if ! git rev-parse --verify --quiet "$base" >/dev/null; then
  echo "warning: '$base' does not resolve; the range gates will be skipped" >&2
  base=""
fi

if [ $scope -eq 1 ]; then
  scope_out="$(bash scripts/ci-scope.sh "$base" HEAD 2>/dev/null)"
  scope_class="$(printf '%s\n' "$scope_out" | sed -n 's/^scope_class=//p')"
  [ -n "$scope_class" ] || scope_class="full"
  [ "$(printf '%s\n' "$scope_out" | sed -n 's/^skip_suites=//p')" = "true" ] && skip_suites=1
  [ "$(printf '%s\n' "$scope_out" | sed -n 's/^skip_analysis=//p')" = "true" ] && skip_analysis=1
  echo "scope: $scope_class (--scope; $base..HEAD)"
fi
echo

run "test helper collisions"      php scripts/check-test-helpers.php

# secret-scan.sh exits 2 when it cannot run at all (no version-matched gitleaks). Treating
# that as a pass would report "no secrets" about a scan that never happened.
if [ -n "${GITLEAKS_BIN:-}" ] || command -v gitleaks >/dev/null 2>&1; then
  if [ -n "$base" ]; then
    run "secret scan"             bash scripts/secret-scan.sh "$base..HEAD"
  else
    run "secret scan"             bash scripts/secret-scan.sh HEAD
  fi
else
  skip "secret scan" "gitleaks 8.30.1 not installed; set GITLEAKS_BIN"
fi

analysis "code style (pint)"      vendor/bin/pint --test
analysis "phpstan"                vendor/bin/phpstan analyse --no-progress --memory-limit=1G
analysis "phpstan null-safety"    vendor/bin/phpstan analyse -c phpstan-strict.neon --no-progress --memory-limit=1G
analysis "realtime syntax"        bash -c 'node --check realtime/online-game-server.cjs && node --check realtime/online-quiz-server.cjs'
analysis "javascript tests"       npm run test:js
analysis "realtime tests"         npm run test:realtime

if python3 -c "pass" >/dev/null 2>&1; then
  analysis "mail feedback handler" python3 scripts/mail-feedback-to-webhook.test.py
  analysis "npm audit gate tests" python3 scripts/npm-audit-gate.test.py
else
  skip "mail feedback handler" "no working python3 on PATH"
  skip "npm audit gate tests" "no working python3 on PATH"
fi

if [ $quick -eq 1 ]; then
  skip "browser tests" "--quick"
  skip "php suite" "--quick"
  skip "frontend build" "--quick"
  skip "composer audit" "--quick"
  skip "npm audit gate" "--quick"
else
  suite "browser tests"           npm run test:browser
  # phpunit.xml pins REDIS_DB=13/14 with force="true", so a second suite running anywhere
  # on this machine shares them and both runs report failures neither can reproduce alone.
  [ $skip_suites -eq 1 ] || echo "  (php suite: no other artisan test may be running on this machine)"
  suite "php suite"               php artisan test
  analysis "frontend build"       npm run build
  # Both read public/build or public/assets, so they can only follow the build above.
  analysis "hashed media"         php scripts/check-hashed-media.php
  analysis "entry chunk graph"    php scripts/check-entry-chunks.php
  analysis "composer audit"       composer audit --locked --no-interaction
  analysis "npm audit gate"       python3 scripts/npm-audit-gate.py
fi

echo
echo "-- summary --"
for i in "${!names[@]}"; do
  printf '%-34s %-5s %s\n' "${names[$i]}" "${states[$i]}" "${notes[$i]}"
done

echo
if [ $failed -gt 0 ]; then
  echo "$failed gate(s) failed, $skipped skipped. Logs in $logs"
  exit 1
fi

if [ $skipped -gt 0 ]; then
  echo "All executed gates passed. $skipped skipped and therefore unproven."
  exit 0
fi

echo "All gates passed."
exit 0
