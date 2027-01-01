#!/usr/bin/env bash
# Runs the .github/workflows/ci.yml gate sequence on this machine. The same jobs also
# run in GitHub Actions, free on this public repository, so the default run carries the
# fast gates only and leaves the browser suite, the PHP suite, the build and the audits
# to Actions (O-453). --full is what a push to a risk area waits for; a deploy waits
# for the green main push run, never for this script.
set -u

root="$(cd "$(dirname "$0")/.." && pwd)"
cd "$root" || exit 1

base="origin/main"
quick=1
scope=0
scope_class=""
skip_php=0
skip_browser=0
chosen=0
scope_out=""
skip_analysis=0
only=""
from=""
selecting=0
list_mode="${CI_LOCAL_LIST:-0}"
selected_labels=""
not_selected=0

for arg in "$@"; do
  case "$arg" in
    --base=*) base="${arg#--base=}" ;;
    --quick) quick=1 ;;
    --full) quick=0 ;;
    --scope) scope=1 ;;
    --only=*) only="${arg#--only=}" ;;
    --from=*) from="${arg#--from=}" ;;
    -h|--help)
      echo "usage: bash scripts/ci-local.sh [--base=<git-ref>] [--full|--quick] [--scope] [--only=<gate>[,<gate>...] | --from=<gate>]"
      echo "  --base   ref the secret-scan range compares against (default origin/main)"
      echo "  --full   also run the build, the browser suite, the PHP suite and the dependency audits; what a risk-area push waits for"
      echo "  --quick  the default: those four are left to GitHub Actions"
      echo "  --scope  skip what a pull request run skips for this diff (scripts/ci-scope.sh); with --full, run only the browser specs it chose"
      echo "  --only   run exactly these gates (case-insensitive label or unique substring)"
      echo "  --from   run this gate and every gate after it"
      echo "  --only and --from re-run what failed and imply --full when they name a --full gate; they never substitute for the run a push waits for"
      exit 0
      ;;
    *) echo "unknown argument: $arg" >&2; exit 2 ;;
  esac
done

if [ -n "$only" ] && [ -n "$from" ]; then
  bash "$0" --help >&2
  echo "--only and --from are mutually exclusive" >&2
  exit 2
fi
[ -n "$only$from" ] && selecting=1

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

  if [ "$list_mode" = 1 ]; then echo "LABEL:$name"; return; fi
  if [ $selecting -eq 1 ] && ! printf '%s\n' "$selected_labels" | grep -Fxq -- "${name,,}"; then
    skip "$name" "not selected"
    return
  fi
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
  if [ "$list_mode" = 1 ]; then echo "LABEL:$1"; return; fi
  printf '%-34s' "$1"
  printf 'SKIP (%s)\n' "$2"
  record "$1" SKIP "$2"
  skipped=$((skipped + 1))
}

redis_client() {
  [ -f "$1" ] || return 0
  sed -n "s/^[[:space:]]*\(export[[:space:]][[:space:]]*\)\{0,1\}REDIS_CLIENT[[:space:]]*=/=/p" "$1" | tail -1 | sed "s/[[:space:]]#.*//; s/[[:space:]\"']//g"
}

php_tests() {
  local wanted named
  wanted="$(redis_client .env.example)"
  named="$(redis_client .env)"
  if [ -n "$wanted" ] && [ -n "$named" ] && [ "$named" != "$wanted" ]; then
    echo "php suite not started: REDIS_CLIENT must be ${wanted#=}, as in .env.example; correct it in .env." >&2
    return 1
  fi
  php artisan test --parallel
}

# The scope-aware wrappers: a skipped gate is recorded as a skip, never as a
# pass, so the summary's "skipped and therefore unproven" line stays true.
php_suite() {
  if [ $skip_php -eq 1 ]; then skip "$1" "scope: $scope_class"; else run "$@"; fi
}

browser_suite() {
  local name="$1" project="$2" specs
  shift 2
  if [ $skip_browser -eq 1 ]; then skip "$name" "scope: $scope_class"; return; fi
  if [ $chosen -eq 0 ]; then run "$name" npm run test:browser -- "--project=$project" "$@"; return; fi
  read -ra specs <<<"$(printf '%s\n' "$scope_out" | sed -n "s/^specs_${project//-/_}=//p")"
  if [ ${#specs[@]} -eq 0 ]; then skip "$name" "scope: no chosen spec runs in $project"; return; fi
  run "$name" bash scripts/ci-browser-specs.sh "$project" "${specs[@]}"
}

analysis() {
  if [ $skip_analysis -eq 1 ]; then skip "$1" "scope: $scope_class"; else run "$@"; fi
}

resolve_gate() {
  local want="${1,,}" label hits=() exact=""
  for label in "${all_labels[@]}"; do
    [ "${label,,}" = "$want" ] && exact="$label"
    case "${label,,}" in *"$want"*) hits+=("$label") ;; esac
  done
  if [ -n "$exact" ]; then printf '%s\n' "$exact"; return 0; fi
  if [ ${#hits[@]} -eq 1 ]; then printf '%s\n' "${hits[0]}"; return 0; fi
  if [ ${#hits[@]} -eq 0 ]; then
    echo "unknown gate: '$1'" >&2
  else
    echo "ambiguous gate '$1' matches: $(printf '%s; ' "${hits[@]}")" >&2
  fi
  echo "valid gates:" >&2
  printf '  %s\n' "${all_labels[@]}" >&2
  return 1
}

if [ $selecting -eq 1 ] && [ "$list_mode" != 1 ]; then
  mapfile -t all_labels < <(CI_LOCAL_LIST=1 bash "$0" --full --base="$base" 2>/dev/null | sed -n 's/^LABEL://p')
  if [ -n "$only" ]; then
    IFS=',' read -ra wanted <<<"$only"
    for want in "${wanted[@]}"; do
      label="$(resolve_gate "$want")" || exit 2
      selected_labels+="${label,,}"$'\n'
    done
  else
    start="$(resolve_gate "$from")" || exit 2
    seen=0
    for label in "${all_labels[@]}"; do
      [ "$label" = "$start" ] && seen=1
      [ $seen -eq 1 ] && selected_labels+="${label,,}"$'\n'
    done
  fi
  not_selected=$(( ${#all_labels[@]} - $(printf '%s' "$selected_labels" | grep -c .) ))
  if [ $quick -eq 1 ] && printf '%s' "$selected_labels" | grep -Fxq -e 'frontend build' -e 'hashed media' -e 'entry chunk graph' -e 'browser tests' -e 'php suite' -e 'composer audit' -e 'npm audit gate'; then
    quick=0
  fi
fi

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
  [ "$(printf '%s\n' "$scope_out" | sed -n 's/^skip_php=//p')" = "true" ] && skip_php=1
  [ "$(printf '%s\n' "$scope_out" | sed -n 's/^skip_browser=//p')" = "true" ] && skip_browser=1
  [ "$scope_class" = surface ] && chosen=1
  [ "$(printf '%s\n' "$scope_out" | sed -n 's/^skip_analysis=//p')" = "true" ] && skip_analysis=1
  echo "scope: $scope_class (--scope; $base..HEAD)"
  echo "scope: whether $base is green, and whether these files were already tested, is asked only in GitHub Actions"
  [ "$skip_php$skip_browser" = 11 ] || [ $quick -eq 0 ] || echo "scope: this diff needs suites that the default run leaves to GitHub Actions"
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
analysis "realtime syntax"        bash -c 'node --check realtime/online-game-server.cjs && node --check realtime/online-quiz-server.cjs && node --check realtime/chess-server.cjs'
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
  skip "frontend build" "default; --full runs it"
  skip "hashed media" "default; --full runs it"
  skip "entry chunk graph" "default; --full runs it"
  skip "browser tests" "default; --full runs it"
  skip "php suite" "default; --full runs it"
  skip "composer audit" "default; --full runs it"
  skip "npm audit gate" "default; --full runs it"
else
  # The suites resolve @vite against public/build, as in ci.yml, so the build runs first
  # whenever either the suites or the asset checks run.
  if [ $skip_php -eq 1 ] && [ $skip_browser -eq 1 ] && [ $skip_analysis -eq 1 ]; then
    skip "frontend build" "scope: $scope_class"
  else
    run "frontend build"          npm run build
  fi
  analysis "hashed media"         php scripts/check-hashed-media.php
  analysis "entry chunk graph"    php scripts/check-entry-chunks.php
  browser_suite "browser tests"           chromium
  browser_suite "turning cases, webkit"   webkit --fully-parallel --workers=2
  browser_suite "grouping cases, webkit"  grouping-webkit --fully-parallel --workers=2
  browser_suite "grouping cases, firefox" grouping-firefox --fully-parallel --workers=2
  # phpunit.xml pins REDIS_DB=13/14 with force="true", so a second suite running anywhere
  # on this machine shares them and both runs report failures neither can reproduce alone.
  [ $skip_php -eq 1 ] || echo "  (php suite: no other artisan test may be running on this machine)"
  php_suite "php suite"           php_tests
  analysis "composer audit"       composer audit --locked --no-interaction
  analysis "npm audit gate"       python3 scripts/npm-audit-gate.py
fi

echo
echo "-- summary --"
for i in "${!names[@]}"; do
  printf '%-34s %-5s %s\n' "${names[$i]}" "${states[$i]}" "${notes[$i]}"
done

echo
if [ $selecting -eq 1 ]; then
  echo "partial run: $not_selected gate(s) not selected; this is not a release gate"
fi
if [ $failed -gt 0 ]; then
  echo "$failed gate(s) failed, $skipped skipped. Logs in $logs"
  exit 1
fi

if [ $skipped -gt 0 ]; then
  echo "All executed gates passed. $skipped skipped and therefore unproven; this is not a release gate."
  exit 0
fi

echo "All gates passed."
exit 0
