#!/usr/bin/env bash
# Classifies a diff so CI and scripts/ci-local.sh run the gates a change of that
# shape can break. Fail-closed: anything this script cannot resolve and any path
# outside every allowlist is a full run. Documents, pictures, wording, server
# areas and single pages may stand in one diff and give the union of their gates;
# deploy/ and scripts/ beside anything else are a full run. The four jobs that
# deploy/release.sh and scripts/verify-check-runs.sh read still run and conclude
# success whatever this says: they refuse a sha whose check-runs are not all
# completed/success, and a skipped job concludes skipped.
#
# The answer is only as good as the base: scripts/ci-base.sh proves it for CI.
#
# usage: scripts/ci-scope.sh <base-ref> <head-ref>
#        scripts/ci-scope.sh --tested-tree | --full
# prints: scope_class=, skip_php=, skip_browser=, skip_analysis=,
#         skip_deploy_cases=, specs_<project>=, browser_matrix=
set -u

MAP="$(cd "${0%/*}" && pwd)/ci-scope-map.tsv"
MACHINE_SECONDS=300
MAX_MACHINES=17

# What decides which tests run or what is released is never cheap.
DECIDER_PATTERN='^scripts/(ci-|verify-check-runs)|^deploy/release'
SPEC_PATTERN='^tests/browser/([a-z0-9-]+/)?[A-Za-z0-9-]+\.spec\.m?js$'
SERVER_TEST_PATTERN='^tests/(Feature|Unit)/.*Test\.php$|^tests/js/([a-z0-9-]+/)?[A-Za-z0-9-]+\.test\.mjs$'
# These tests render the pages the browser specs open, so they are browser fixtures.
RENDERER_PATTERN='PagesRenderTest\.php$'
ASSET_PATTERN='^public/images/.*\.(webp|png|jpe?g|svg|avif|gif|ico)$'
DOCS_PATTERN='\.md$|^LICENSE$'
LOCALE_PATTERN='^lang/.*\.php$'
INFRA_PATTERN='^(deploy|scripts)/'

TMP=""
cleanup() { [ -z "$TMP" ] || rm -rf -- "$TMP"; }
trap cleanup EXIT

# Shares the chromium specs between machines, the longest first, each to the
# machine with the least work so far.
chosen_machines() {
    local spec seconds
    for spec in $specs_chromium; do
        seconds="$(awk -F'\t' -v spec="$spec" '$1 == "seconds" && $2 == spec { print $3 }' "$MAP")"
        printf '%s %s\n' "${seconds:-40}" "$spec"
    done | sort -k1,1nr -k2,2 | awk -v size="$MACHINE_SECONDS" -v most="$MAX_MACHINES" '
        { seconds[NR] = $1; spec[NR] = $2; total += $1 }
        END {
            machines = int((total + size - 1) / size)
            if (machines < 1) machines = 1
            if (machines > NR) machines = NR
            if (machines > most) machines = most
            for (i = 1; i <= NR; i++) {
                least = 1
                for (m = 2; m <= machines; m++) if (work[m] < work[least]) least = m
                work[least] += seconds[i]
                list[least] = list[least] (list[least] == "" ? "" : " ") spec[i]
            }
            for (m = 1; m <= machines; m++)
                printf "{\"shard\":\"chosen %d of %d\",\"project\":\"chromium\",\"engine\":\"chromium\",\"specs\":\"%s\"}\n", m, machines, list[m]
        }'
}

chosen_matrix() {
    local rows more
    rows="$(chosen_machines)"
    for more in "webkit webkit $specs_webkit" "grouping-webkit webkit $specs_grouping_webkit" "grouping-firefox firefox $specs_grouping_firefox"; do
        set -- $more
        [ $# -gt 2 ] || continue
        rows="$rows
{\"shard\":\"chosen $1\",\"project\":\"$1\",\"engine\":\"$2\",\"specs\":\"${*:3}\"}"
    done
    printf '%s\n' "$rows" | paste -sd, -
}

specs_chromium=""
specs_webkit=""
specs_grouping_webkit=""
specs_grouping_firefox=""

emit() {
    local class="$1" php=true browser=true analysis=false deploy=true rows=""
    case "$class" in
        docs|tested-tree) analysis=true ;;
        infra) deploy=false ;;
        server) php=false ;;
        surface)
            php=false
            [ -z "$specs_chromium" ] || browser=false
            ;;
        full) php=false; browser=false; deploy=false ;;
    esac
    # A matrix may not be empty, so a run without browser cases keeps one machine
    # whose steps are all skipped and whose success the browser job still demands.
    if [ "$class" = full ]; then
        rows='{"shard":1},{"shard":2},{"shard":3},{"shard":4},{"shard":5},{"shard":6},{"shard":7},{"shard":8},{"shard":9},{"shard":10},{"shard":11},{"shard":12},{"shard":13},{"shard":14},{"shard":15},{"shard":16},{"shard":17},{"shard":18}'
    elif [ "$browser" = true ]; then
        rows='{"shard":"none"}'
    else
        rows="$(chosen_matrix)"
    fi
    printf 'scope_class=%s\n' "$class"
    printf 'skip_php=%s\n' "$php"
    printf 'skip_browser=%s\n' "$browser"
    printf 'skip_analysis=%s\n' "$analysis"
    printf 'skip_deploy_cases=%s\n' "$deploy"
    printf 'specs_chromium=%s\n' "$specs_chromium"
    printf 'specs_webkit=%s\n' "$specs_webkit"
    printf 'specs_grouping_webkit=%s\n' "$specs_grouping_webkit"
    printf 'specs_grouping_firefox=%s\n' "$specs_grouping_firefox"
    printf 'browser_matrix={"include":[%s]}\n' "$rows"
}

full() {
    specs_chromium=""
    specs_webkit=""
    specs_grouping_webkit=""
    specs_grouping_firefox=""
    emit full
    [ $# -gt 0 ] && printf 'ci-scope: full run: %s\n' "$1" >&2
    exit 0
}

case "${1:-}" in
    --tested-tree) emit tested-tree; exit 0 ;;
    --full) full "asked for" ;;
esac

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

# A deletion or a rename is never a scope class: the file a test or a gate reads is
# gone, and only the suites can say which one noticed.
status="$(git diff --name-status "$merge_base" "$head" 2>/dev/null)" || full "cannot diff $merge_base..$head"
printf '%s\n' "$status" | grep -qE '^[DR]' && full "the diff deletes or renames a path"

changed="$(git diff --name-only "$merge_base" "$head" 2>/dev/null)" || full "cannot diff $merge_base..$head"

[ -n "$changed" ] || full "the diff is empty"

[ -r "$MAP" ] || full "no readable map at $MAP"

server_paths=()
page_paths=()
page_surfaces=()
while IFS="$(printf '\t')" read -r kind area path _; do
    case "$kind" in
        server) server_paths+=("$path") ;;
        page) page_surfaces+=("$area"); page_paths+=("$path") ;;
    esac
done < "$MAP"

is_server_path() {
    local pattern
    for pattern in ${server_paths[@]+"${server_paths[@]}"}; do
        # shellcheck disable=SC2254
        case "$1" in $pattern) return 0 ;; esac
    done
    return 1
}

surface_of() {
    local i
    for i in ${page_paths[@]+"${!page_paths[@]}"}; do
        # shellcheck disable=SC2254
        case "$1" in ${page_paths[$i]}) printf '%s\n' "${page_surfaces[$i]}" ;; esac
    done
}

# A spec outside the CI configuration runs in no CI job, so nothing would test it.
is_ci_spec() {
    local config folder
    printf '%s' "$1" | grep -Eq "$SPEC_PATTERN" || return 1
    config="$(git show "$head:tests/browser/playwright.config.js" 2>/dev/null | grep 'testIgnore:')" || return 1
    folder="${1#tests/browser/}"
    case "$folder" in */*) folder="${folder%%/*}/**" ;; esac
    ! printf '%s' "$config" | grep -qF "'$folder'"
}

# The suites these files would skip are what reads them: a proxy rule asserted by a
# PHP test, a picture builder a browser spec imports.
is_named_by_a_suite() {
    [ -d tests ] || return 0
    grep -rqF -- "$1" tests/Feature tests/Unit tests/Support tests/browser app 2>/dev/null
}

classify_path() {
    case "$1" in
        .github/ISSUE_TEMPLATE/*) printf docs; return ;;
        .github/*) printf full; return ;;
    esac
    if printf '%s' "$1" | grep -Eq "$DECIDER_PATTERN"; then printf full
    elif printf '%s' "$1" | grep -Eq "$ASSET_PATTERN"; then printf assets
    elif printf '%s' "$1" | grep -Eq "$DOCS_PATTERN"; then printf docs
    elif printf '%s' "$1" | grep -Eq "$LOCALE_PATTERN"; then printf locale
    elif printf '%s' "$1" | grep -Eq "$INFRA_PATTERN"; then
        if is_named_by_a_suite "$1"; then printf full; else printf infra; fi
    elif printf '%s' "$1" | grep -Eq "$RENDERER_PATTERN"; then printf full
    elif printf '%s' "$1" | grep -Eq "$SERVER_TEST_PATTERN"; then printf server
    elif is_server_path "$1"; then printf server
    elif is_ci_spec "$1"; then printf surface
    elif [ -n "$(surface_of "$1")" ]; then printf surface
    else printf full
    fi
}

chosen=""
choose_specs() {
    local surface specs
    if is_ci_spec "$1"; then
        chosen="$chosen${1#tests/browser/}
"
        return
    fi
    for surface in $(surface_of "$1"); do
        specs="$(awk -F'\t' -v surface="$surface" '$1 == "specs" && $2 == surface { print $3 }' "$MAP")"
        [ -n "$specs" ] || full "the map names no specs for $surface"
        [ "$specs" = - ] && continue
        chosen="$chosen$(printf '%s' "$specs" | tr ' ' '\n')
"
    done
}

class=""
locale_files=""
classes=" "
while IFS= read -r path; do
    [ -n "$path" ] || continue
    path_class="$(classify_path "$path")"
    [ "$path_class" = full ] && full "$path is outside every scope class"
    [ "$path_class" = locale ] && locale_files="$locale_files$path
"
    [ "$path_class" = surface ] && choose_specs "$path"
    case "$classes" in *" $path_class "*) ;; *) classes="$classes$path_class " ;; esac
done <<EOF
$changed
EOF

case "$classes" in
    " ") full "the diff names no file" ;;
    " infra ") class=infra ;;
    *" infra "*) full "deploy/ or scripts/ beside${classes/ infra / }: a mixed diff" ;;
    *" surface "*) class=surface ;;
    *" server "*) class=server ;;
    *" locale "*) class=locale ;;
    *" assets "*) class=assets ;;
    *) class=docs ;;
esac

# The second engines carry the tag in the spec or in the support file it drives.
carries_tag() {
    local body module
    body="$(git show "$head:tests/browser/$1" 2>/dev/null)" || full "tests/browser/$1 is not readable at $head"
    printf '%s' "$body" | grep -qF -- "$2" && return 0
    for module in $(printf '%s' "$body" | grep -oE "'\./support/[A-Za-z0-9_/.-]+'" | tr -d "'"); do
        git show "$head:tests/browser/${module#./}" 2>/dev/null | grep -qF -- "$2" && return 0
    done
    return 1
}

if [ "$class" = surface ]; then
    for spec in $(printf '%s' "$chosen" | sort -u); do
        is_ci_spec "tests/browser/$spec" || full "the map names tests/browser/$spec, which CI does not run"
        git cat-file -e "$head:tests/browser/$spec" 2>/dev/null || full "the map names tests/browser/$spec, which does not exist"
        specs_chromium="$specs_chromium${specs_chromium:+ }$spec"
        case "$spec" in
            grouping-play*.spec.js)
                if carries_tag "$spec" @engines; then
                    specs_grouping_webkit="$specs_grouping_webkit${specs_grouping_webkit:+ }$spec"
                    specs_grouping_firefox="$specs_grouping_firefox${specs_grouping_firefox:+ }$spec"
                fi
                ;;
            live-broadcast-hide.spec.js|online-tug-*.spec.js)
                if carries_tag "$spec" @turn; then
                    specs_webkit="$specs_webkit${specs_webkit:+ }$spec"
                fi
                ;;
        esac
    done
fi

# Wording may stay out of a full run only while no key and no :placeholder moves
# and no changed value is asserted anywhere: a key or placeholder added, removed or
# renamed is a runtime failure, and a value this repository's tests assert as a
# literal is a red test, and the suites being skipped are what would have caught
# either.
if [ -n "$locale_files" ]; then
    command -v php >/dev/null 2>&1 || full "no php on PATH to compare locale key sets"
    TMP="$(mktemp -d "${TMPDIR:-/tmp}/ci-scope.XXXXXX")" || full "cannot create a temporary directory"

    keys_of() {
        env -u GITHUB_OUTPUT -u GITHUB_ENV -u GITHUB_STATE -u GITHUB_PATH -u GITHUB_STEP_SUMMARY \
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
' "$1" 2>/dev/null
    }

    # Both sides of every key whose value moved, base64 per line so a value
    # holding a newline or a quote survives the hand-off.
    changed_values_of() {
        env -u GITHUB_OUTPUT -u GITHUB_ENV -u GITHUB_STATE -u GITHUB_PATH -u GITHUB_STEP_SUMMARY \
            php -d error_reporting=0 -d display_errors=0 -r '
$flatten = function ($node, $prefix, &$out) use (&$flatten) {
    foreach ($node as $key => $value) {
        $flat = $prefix === "" ? (string) $key : $prefix . "." . $key;
        if (is_array($value)) { $flatten($value, $flat, $out); continue; }
        if (! is_string($value)) { exit(1); }
        $out[$flat] = $value;
    }
};
$before = require $argv[1];
$after = require $argv[2];
if (! is_array($before) || ! is_array($after)) { exit(1); }
$old = [];
$new = [];
$flatten($before, "", $old);
$flatten($after, "", $new);
$placeholders = function ($text) {
    preg_match_all("/:[A-Za-z_][A-Za-z0-9_]*/", $text, $found);
    sort($found[0]);
    return $found[0];
};
foreach ($new as $key => $value) {
    if (! array_key_exists($key, $old)) { echo base64_encode($value), "\n"; continue; }
    if ($old[$key] === $value) { continue; }
    if ($placeholders($old[$key]) !== $placeholders($value)) { exit(2); }
    echo base64_encode($value), "\n", base64_encode($old[$key]), "\n";
}
foreach ($old as $key => $value) {
    if (! array_key_exists($key, $new)) { echo base64_encode($value), "\n"; }
}
' "$1" "$2" 2>/dev/null
    }

    : > "$TMP/values"
    while IFS= read -r path; do
        [ -n "$path" ] || continue
        git show "$merge_base:$path" > "$TMP/before.php" 2>/dev/null || full "$path is not readable at $merge_base"
        git show "$head:$path" > "$TMP/after.php" 2>/dev/null || full "$path is not readable at $head"
        before="$(keys_of "$TMP/before.php")" || full "$path cannot be parsed at $merge_base"
        after="$(keys_of "$TMP/after.php")" || full "$path cannot be parsed at $head"
        [ "$before" = "$after" ] || full "$path changes its translation key set"
        changed_values_of "$TMP/before.php" "$TMP/after.php" >> "$TMP/values"
        case $? in
            0) ;;
            2) full "$path changes a :placeholder of a translation value" ;;
            *) full "$path holds a value this classifier cannot compare" ;;
        esac
    done <<EOF
$locale_files
EOF

    if [ -s "$TMP/values" ]; then
        [ -d tests ] || full "no tests/ tree to prove the changed values are unasserted"
        verdict="$(env -u GITHUB_OUTPUT -u GITHUB_ENV -u GITHUB_STATE -u GITHUB_PATH -u GITHUB_STEP_SUMMARY \
            php -d error_reporting=0 -d display_errors=0 -r '
$values = [];
while (($line = fgets(STDIN)) !== false) {
    $line = trim($line);
    if ($line === "") { continue; }
    $value = base64_decode($line, true);
    if ($value === false || $value === "") { echo "a changed translation value is empty or unreadable"; exit(1); }
    $values[] = $value;
}
if ($values === []) { exit(0); }
$snippet = function ($text) {
    $text = preg_replace("/\s+/u", " ", $text);
    return mb_strlen($text) > 48 ? mb_substr($text, 0, 48) . "..." : $text;
};
$literalDirs = ["tests/Feature", "tests/Unit", "tests/browser"];
$assertions = "/\b(?:assertSee|assertSeeText|assertDontSee|toContainText|getByText|toHaveText)\(\s*([\x27\"])((?:\\\\.|(?!\\1).)*)\\1/s";
$literals = [];
$files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator("tests", FilesystemIterator::SKIP_DOTS));
foreach ($files as $file) {
    if (! $file->isFile()) { continue; }
    $path = $file->getPathname();
    $body = @file_get_contents($path);
    if ($body === false) { echo "tests/ holds a file this classifier cannot read: " . $path; exit(1); }
    $unescaped = preg_replace("/\\\\(.)/s", "$1", $body);
    if ($unescaped === null) { echo "tests/ holds a file this classifier cannot normalise: " . $path; exit(1); }
    foreach ($values as $value) {
        if (str_contains($body, $value) || str_contains($unescaped, $value)) {
            echo "the changed translation value \"" . $snippet($value) . "\" occurs in " . $path;
            exit(1);
        }
    }
    $inLiteralDir = false;
    foreach ($literalDirs as $dir) {
        if (str_starts_with($path, $dir . "/")) { $inLiteralDir = true; break; }
    }
    if (! $inLiteralDir) { continue; }
    if (preg_match_all($assertions, $body, $matches, PREG_SET_ORDER) === false) {
        echo "the assertion scan failed on " . $path;
        exit(1);
    }
    foreach ($matches as $match) {
        $literal = stripcslashes($match[2]);
        if (mb_strlen($literal) < 4) { continue; }
        if (preg_match("/\pL/u", $literal) !== 1) { continue; }
        $literals[$literal][] = $path;
    }
}
foreach ($literals as $literal => $paths) {
    foreach ($values as $value) {
        if (str_contains($value, $literal)) {
            echo "the asserted literal \"" . $snippet((string) $literal) . "\" from " . $paths[0] . " is part of a changed translation value";
            exit(1);
        }
    }
}
' < "$TMP/values" 2>/dev/null)" || full "${verdict:-a changed translation value is asserted by a test}"
    fi
fi

emit "$class"
