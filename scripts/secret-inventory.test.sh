#!/usr/bin/env bash
set -euo pipefail

root="$(cd "$(dirname "$0")/.." && pwd)"
inventory="$root/scripts/secret-inventory.sh"

if [ ! -f "$inventory" ]; then
    echo "missing scripts/secret-inventory.sh" >&2
    exit 1
fi

test_dir="$(mktemp -d "${TMPDIR:-/tmp}/secret-inventory-test.XXXXXX")"
trap 'rm -rf "$test_dir"' EXIT

fail() {
    echo "failed: $1" >&2
    exit 1
}

ok() {
    echo "ok: $1"
}

stub="$test_dir/gitleaks"
export EXPECTED_GITLEAKS_CONFIG="$root/scripts/secret-inventory.gitleaks.toml"
cat > "$stub" <<'STUB'
#!/usr/bin/env bash
set -euo pipefail

mode="${FAKE_GITLEAKS_MODE:-findings}"

if [ "${1:-}" = "version" ]; then
    if [ "$mode" = "version" ]; then
        echo "8.29.0"
    else
        echo "8.30.1"
    fi
    exit 0
fi

[ "${1:-}" = "dir" ] || exit 2
scan_root="${2:-}"
report=""
config=""
shift 2
while [ "$#" -gt 0 ]; do
    case "$1" in
        --report-path) report="$2"; shift 2 ;;
        --config) config="$2"; shift 2 ;;
        *) shift ;;
    esac
done

[ -n "$report" ] || exit 2
[ "$config" = "$EXPECTED_GITLEAKS_CONFIG" ] || exit 2

case "$mode" in
    scanner) exit 2 ;;
    malformed) printf '{not-json' > "$report"; exit 1 ;;
    clean) printf '[]' > "$report"; exit 0 ;;
esac

SCAN_ROOT="$scan_root" REPORT_PATH="$report" php -n -r '
$root = getenv("SCAN_ROOT");
$record = [[
    "RuleID" => "generic-api-key",
    "StartLine" => 17,
    "File" => $root."/nested/path with space\tO‘zbek.php",
    "Secret" => "fake-inventory-secret",
    "Match" => "api_key=fake-inventory-match",
    "Fingerprint" => "fake-source-fingerprint",
    "Entropy" => 9.9,
]];
file_put_contents(getenv("REPORT_PATH"), json_encode($record, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
'
exit 1
STUB
chmod 0755 "$stub"

root_one="$test_dir/root one"
root_two="$test_dir/root-two"
mkdir -p "$root_one/nested" "$root_two/nested"
output="$test_dir/inventory.jsonl"

set +e
captured="$(GITLEAKS_BIN="$stub" FAKE_GITLEAKS_MODE=findings bash "$inventory" \
    --output "$output" --root "one=$root_one" --root "two=$root_two" 2>&1)"
status=$?
set -e

[ "$status" -eq 1 ] || fail "finding status"
[ "$(stat -c '%a' "$output")" = "600" ] || fail "finding mode"
[ "$(wc -l < "$output")" -eq 2 ] || fail "multiple roots"

for forbidden in fake-inventory-secret fake-inventory-match fake-source-fingerprint; do
    [[ "$captured$(cat "$output")" != *"$forbidden"* ]] || fail "finding redaction"
done

php -n -r '
$expected = ["line", "location_hash", "path", "root", "rule"];
$seen = [];
foreach (file($argv[1], FILE_IGNORE_NEW_LINES) as $line) {
    $row = json_decode($line, true, 512, JSON_THROW_ON_ERROR);
    $keys = array_keys($row);
    sort($keys);
    $hash = hash("sha256", $row["root"]."\0".$row["path"]."\0".$row["rule"]."\0".$row["line"]);
    if ($keys !== $expected || ! is_int($row["line"]) || ! hash_equals($hash, $row["location_hash"])) {
        exit(1);
    }
    $seen[$row["root"]] = $row["path"];
}
if ($seen !== ["one" => "nested/path with space\tO‘zbek.php", "two" => "nested/path with space\tO‘zbek.php"]) {
    exit(1);
}
' "$output" || fail "metadata schema"
ok "metadata-only findings"

failure_case() {
    local name="$1"
    local mode="$2"
    local label="$3"
    local path="$4"
    local case_dir="$test_dir/failure-$name"
    local preserved="$case_dir/inventory.jsonl"
    local before after result exit_code

    mkdir -p "$case_dir/tmp"
    printf 'known-good\n' > "$preserved"
    chmod 0600 "$preserved"
    before="$(sha256sum "$preserved" | cut -d ' ' -f1)"

    set +e
    result="$(TMPDIR="$case_dir/tmp" GITLEAKS_BIN="$stub" FAKE_GITLEAKS_MODE="$mode" bash "$inventory" \
        --output "$preserved" --root "$label=$path" 2>&1)"
    exit_code=$?
    set -e

    after="$(sha256sum "$preserved" | cut -d ' ' -f1)"
    [ "$exit_code" -eq 2 ] || fail "$name exit"
    [ "$before" = "$after" ] || fail "$name preservation"
    [ "$(stat -c '%a' "$preserved")" = "600" ] || fail "$name mode"
    [[ "$result" == *"$label"* ]] || fail "$name diagnostic"
    [[ "$result" != *"fake-inventory"* ]] || fail "$name output"
    [ -z "$(find "$case_dir/tmp" -mindepth 1 -print -quit)" ] || fail "$name cleanup"
    [ -z "$(find "$case_dir" -maxdepth 1 -name '.secret-inventory.*' -print -quit)" ] || fail "$name raw cleanup"
    ok "$name preservation"
}

failure_case version version versioned "$root_one"
failure_case missing findings absent "$test_dir/does-not-exist"
failure_case scanner scanner scanner "$root_one"
failure_case malformed malformed malformed "$root_one"

configless_root="$test_dir/configless"
mkdir -p "$configless_root/scripts" "$configless_root/tmp"
cp "$inventory" "$root/scripts/sanitize-gitleaks-report.php" "$configless_root/scripts/"
configless_output="$configless_root/inventory.jsonl"
printf 'known-good\n' > "$configless_output"
chmod 0600 "$configless_output"
configless_before="$(sha256sum "$configless_output" | cut -d ' ' -f1)"
set +e
TMPDIR="$configless_root/tmp" EXPECTED_GITLEAKS_CONFIG="$configless_root/scripts/secret-inventory.gitleaks.toml" \
    GITLEAKS_BIN="$stub" FAKE_GITLEAKS_MODE=findings bash "$configless_root/scripts/secret-inventory.sh" \
    --output "$configless_output" --root "configless=$root_one" >/dev/null 2>&1
configless_status=$?
set -e
[ "$configless_status" -eq 2 ] || fail "missing config exit"
[ "$configless_before" = "$(sha256sum "$configless_output" | cut -d ' ' -f1)" ] || fail "missing config preservation"
ok "missing config preservation"

clean_output="$test_dir/clean.jsonl"
GITLEAKS_BIN="$stub" FAKE_GITLEAKS_MODE=clean bash "$inventory" --output "$clean_output" --root "clean=$root_one"
[ ! -s "$clean_output" ] || fail "clean output"
[ "$(stat -c '%a' "$clean_output")" = "600" ] || fail "clean mode"
ok "clean scan"

real_gitleaks="$(command -v gitleaks || true)"
if [ -n "$real_gitleaks" ] && [ "$("$real_gitleaks" version 2>/dev/null | tr -d '[:space:]')" = "8.30.1" ]; then
    bot_root="$test_dir/bot-root"
    mkdir -p "$bot_root/bot"
    fake_bot_token="123456789:$(printf 'AAFakeInventoryTokenForTests_0123456789' | cut -c1-35)"
    printf '<?php\n$token = "%s";\n$url = "https://api.telegram.org/bot%s/sendMessage";\n' \
        "$fake_bot_token" "$fake_bot_token" > "$bot_root/bot/send.php"
    bot_output="$test_dir/bot.jsonl"

    set +e
    bot_captured="$(bash "$inventory" --output "$bot_output" --root "bots=$bot_root" 2>&1)"
    bot_status=$?
    set -e

    [ "$bot_status" -eq 1 ] || fail "telegram token status"
    [[ "$bot_captured$(cat "$bot_output")" != *"$fake_bot_token"* ]] || fail "telegram token redaction"
    [[ "$bot_captured$(cat "$bot_output")" != *"AAFakeInventoryToken"* ]] || fail "telegram token fragment"
    [ "$(grep -c '"rule":"telegram-bot-token"' "$bot_output")" -eq 2 ] || fail "telegram token rule"
    grep -q '"path":"bot/send.php"' "$bot_output" || fail "telegram token path"
    ok "telegram bot token rule"
else
    echo "skip: telegram bot token rule needs gitleaks 8.30.1"
fi
