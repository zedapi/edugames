#!/usr/bin/env bash
set -euo pipefail

GITLEAKS_VERSION="8.30.1"
script_root="$(cd "$(dirname "$0")/.." && pwd)"
sanitizer="$script_root/scripts/sanitize-gitleaks-report.php"
gitleaks_config="$script_root/scripts/secret-inventory.gitleaks.toml"
output=""
declare -a labels=()
declare -a paths=()
declare -A seen_labels=()

fail() {
    local label="${1:-configuration}"
    echo "secret inventory failed for root $label" >&2
    exit 2
}

while [ "$#" -gt 0 ]; do
    case "$1" in
        --output)
            [ "$#" -ge 2 ] || fail
            output="$2"
            shift 2
            ;;
        --root)
            [ "$#" -ge 2 ] || fail
            entry="$2"
            label="${entry%%=*}"
            path="${entry#*=}"
            if [ "$entry" = "$label" ] || [[ ! "$label" =~ ^[A-Za-z0-9_-]+$ ]] || [ -z "$path" ] || [ -n "${seen_labels[$label]:-}" ]; then
                fail "$label"
            fi
            seen_labels[$label]=1
            labels+=("$label")
            paths+=("$path")
            shift 2
            ;;
        *)
            fail
            ;;
    esac
done

[ -n "$output" ] || fail
[ "${#labels[@]}" -gt 0 ] || fail
[ -f "$sanitizer" ] || fail "${labels[0]}"
[ -f "$gitleaks_config" ] || fail "${labels[0]}"

bin="${GITLEAKS_BIN:-}"
if [ -z "$bin" ]; then
    bin="$(command -v gitleaks || true)"
fi
[ -n "$bin" ] && [ -x "$bin" ] || fail "${labels[0]}"

found="$($bin version 2>/dev/null | tr -d '[:space:]' || true)"
[ "$found" = "$GITLEAKS_VERSION" ] || fail "${labels[0]}"

output_parent="$(dirname "$output")"
[ -d "$output_parent" ] || fail "${labels[0]}"
output_parent="$(cd "$output_parent" && pwd -P)"
output="$output_parent/$(basename "$output")"

work_dir="$(mktemp -d "$output_parent/.secret-inventory.XXXXXX")" || fail "${labels[0]}"
chmod 0700 "$work_dir" || fail "${labels[0]}"

cleanup() {
    rm -rf -- "$work_dir"
}
trap cleanup EXIT

staging="$work_dir/inventory.jsonl"
: > "$staging"
chmod 0600 "$staging"
result=0

for index in "${!labels[@]}"; do
    label="${labels[$index]}"
    path="${paths[$index]}"

    [ -d "$path" ] && [ -r "$path" ] || fail "$label"
    canonical_root="$(cd "$path" && pwd -P)" || fail "$label"
    raw_report="$work_dir/raw-$index.json"
    sanitized="$work_dir/safe-$index.jsonl"

    set +e
    "$bin" dir "$canonical_root" \
        --config "$gitleaks_config" \
        --no-banner \
        --redact=100 \
        --report-format=json \
        --report-path "$raw_report" \
        --max-target-megabytes=50 \
        >/dev/null 2>&1
    scan_status=$?
    set -e

    if [ "$scan_status" -ne 0 ] && [ "$scan_status" -ne 1 ]; then
        fail "$label"
    fi

    if ! php -n "$sanitizer" "$raw_report" "$label" "$canonical_root" > "$sanitized" 2>/dev/null; then
        fail "$label"
    fi

    cat "$sanitized" >> "$staging" || fail "$label"
    if [ "$scan_status" -eq 1 ]; then
        result=1
    fi
done

chmod 0600 "$staging" || fail "${labels[0]}"
mv -f -- "$staging" "$output" || fail "${labels[0]}"
trap - EXIT
cleanup
exit "$result"
