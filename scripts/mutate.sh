#!/usr/bin/env bash
# Local mutation run for one class against the tests that name it. Never wired into CI
# (Actions minutes rule); docs/ai/mutation-testing.md is the procedure.
set -u

class="${1:-}"
if [ -z "$class" ]; then
  echo 'usage: PCOV_SO=/path/to/pcov.so bash scripts/mutate.sh "App\Services\Games\GameSetQuota" [pest options]' >&2
  exit 2
fi
shift

root="$(cd "$(dirname "$0")/.." && pwd)"
cd "$root" || exit 1

if ! php -m 2>/dev/null | grep -qix pcov; then
  if [ -z "${PCOV_SO:-}" ] || [ ! -f "$PCOV_SO" ]; then
    echo "pcov is not loaded; build it and set PCOV_SO (docs/ai/mutation-testing.md)" >&2
    exit 2
  fi
  ini_dir="$(mktemp -d)"
  printf 'extension=%s\npcov.enabled=1\nmemory_limit=2G\n' "$PCOV_SO" > "$ini_dir/pcov.ini"
  export PHP_INI_SCAN_DIR="${PHP_INI_SCAN_DIR:-}:$ini_dir"
fi

short="${class##*\\}"
mapfile -t files < <(grep -rlF -- "$short" tests/Feature tests/Unit | sort)
if [ "${#files[@]}" -eq 0 ]; then
  echo "no test file names $short" >&2
  exit 2
fi

config="$root/phpunit.mutate-$$.xml"
trap 'rm -f "$config"' EXIT

php -r '
  $xml = file_get_contents($argv[1]);
  $suite = "<testsuites>\n        <testsuite name=\"Mutation\">\n";
  foreach (array_slice($argv, 3) as $file) {
      $suite .= "            <file>".htmlspecialchars($file)."</file>\n";
  }
  $suite .= "        </testsuite>\n    </testsuites>";
  file_put_contents($argv[2], preg_replace("#<testsuites>.*?</testsuites>#s", $suite, $xml, 1));
' phpunit.xml "$config" "${files[@]}" 2>/dev/null

processes=--processes=4
for arg in "$@"; do
  case "$arg" in --processes=*) processes= ;; esac
done

echo "mutating $class against ${#files[@]} test file(s)"
vendor/bin/pest -c "$config" --mutate --class="$class" --parallel $processes "$@"
