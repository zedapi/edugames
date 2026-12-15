#!/usr/bin/env bash
# Classifies a diff so CI and scripts/ci-local.sh can skip the gates a change of
# that shape cannot break. Fail-closed: anything this script cannot resolve, any
# path outside every class allowlist, and any diff mixing two classes is a full
# run. Every CI job still runs and concludes success whatever this says, because
# deploy/release.sh and scripts/verify-check-runs.sh refuse a sha whose
# check-runs are not all completed/success and a skipped job concludes skipped.
#
# usage: scripts/ci-scope.sh <base-ref> <head-ref>
# prints: assets_only=, scope_class=, skip_suites=, skip_analysis=
set -u

ASSET_PATTERN='^public/images/.*\.(webp|png|jpe?g|svg|avif|gif|ico)$'
DOCS_PATTERN='\.md$|^LICENSE$'
LOCALE_PATTERN='^lang/.*\.php$'
INFRA_PATTERN='^(deploy|scripts)/'

TMP=""
cleanup() { [ -z "$TMP" ] || rm -rf -- "$TMP"; }
trap cleanup EXIT

emit() {
    local class="$1" assets=false suites=true analysis=false
    [ "$class" = assets ] && assets=true
    [ "$class" = docs ] && analysis=true
    [ "$class" = full ] && suites=false
    printf 'assets_only=%s\n' "$assets"
    printf 'scope_class=%s\n' "$class"
    printf 'skip_suites=%s\n' "$suites"
    printf 'skip_analysis=%s\n' "$analysis"
}

full() {
    emit full
    [ $# -gt 0 ] && printf 'ci-scope: full run: %s\n' "$1" >&2
    exit 0
}

[ $# -eq 2 ] || full "expected a base and a head ref"

base="$1"
head="$2"

case "$base" in
    ''|0000000000000000000000000000000000000000) full "no usable base ref" ;;
esac

git rev-parse --verify --quiet "$base^{commit}" >/dev/null || full "base ref $base is not in this clone"
git rev-parse --verify --quiet "$head^{commit}" >/dev/null || full "head ref $head is not in this clone"

# The merge base, so the comparison is what this branch adds and not what main
# gained beside it; a two-dot diff against a moved base reports unrelated files.
merge_base="$(git merge-base "$base" "$head" 2>/dev/null)" || full "no merge base for $base and $head"
[ -n "$merge_base" ] || full "no merge base for $base and $head"

changed="$(git diff --name-only "$merge_base" "$head" 2>/dev/null)" || full "cannot diff $merge_base..$head"

[ -n "$changed" ] || full "the diff is empty"

classify_path() {
    case "$1" in
        .github/ISSUE_TEMPLATE/*) printf docs; return ;;
        .github/*) printf full; return ;;
    esac
    if printf '%s' "$1" | grep -Eq "$ASSET_PATTERN"; then printf assets
    elif printf '%s' "$1" | grep -Eq "$DOCS_PATTERN"; then printf docs
    elif printf '%s' "$1" | grep -Eq "$LOCALE_PATTERN"; then printf locale
    elif printf '%s' "$1" | grep -Eq "$INFRA_PATTERN"; then printf infra
    else printf full
    fi
}

class=""
locale_files=""
while IFS= read -r path; do
    [ -n "$path" ] || continue
    path_class="$(classify_path "$path")"
    [ "$path_class" = full ] && full "$path is outside every scope class"
    [ "$path_class" = locale ] && locale_files="$locale_files$path
"
    if [ -z "$class" ]; then
        class="$path_class"
    elif [ "$class" != "$path_class" ]; then
        full "$path is $path_class, beside $class: a mixed diff"
    fi
done <<EOF
$changed
EOF

[ -n "$class" ] || full "the diff names no file"

# A locale diff may skip the suites only while no key moves: a key added,
# removed or renamed is a runtime failure that only the suites catch.
if [ "$class" = locale ]; then
    command -v php >/dev/null 2>&1 || full "no php on PATH to compare locale key sets"
    TMP="$(mktemp -d "${TMPDIR:-/tmp}/ci-scope.XXXXXX")" || full "cannot create a temporary directory"

    keys_of() {
        git show "$1:$2" > "$TMP/file.php" 2>/dev/null || return 1
        php -d error_reporting=0 -d display_errors=0 -r '
$data = require $argv[1];
if (! is_array($data)) { exit(1); }
$keys = [];
$walk = function ($node, $prefix) use (&$walk, &$keys) {
    foreach ($node as $key => $value) {
        $flat = $prefix === "" ? (string) $key : $prefix . "." . $key;
        $keys[] = $flat;
        if (is_array($value)) { $walk($value, $flat); }
    }
};
$walk($data, "");
sort($keys);
echo implode("\n", $keys), "\n";
' "$TMP/file.php" 2>/dev/null || return 1
    }

    while IFS= read -r path; do
        [ -n "$path" ] || continue
        before="$(keys_of "$merge_base" "$path")" || full "$path cannot be read or parsed at $merge_base"
        after="$(keys_of "$head" "$path")" || full "$path cannot be read or parsed at $head"
        [ "$before" = "$after" ] || full "$path changes its translation key set"
    done <<EOF
$locale_files
EOF
fi

emit "$class"
