#!/usr/bin/env bash
# Classifies a diff so CI can skip the browser and PHP suites for a change that
# touches nothing but catalogue imagery. Fail-closed: anything this script cannot
# resolve, and any path outside the asset allowlist, classifies as a full run.
#
# usage: scripts/ci-scope.sh <base-ref> <head-ref>
# prints: assets_only=true | assets_only=false
set -u

ASSET_PATTERN='^public/images/.*\.(webp|png|jpe?g|svg|avif|gif|ico)$'

full() {
    printf 'assets_only=false\n'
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

while IFS= read -r path; do
    [ -n "$path" ] || continue
    printf '%s' "$path" | grep -Eq "$ASSET_PATTERN" || full "$path is not catalogue imagery"
done <<EOF
$changed
EOF

printf 'assets_only=true\n'
