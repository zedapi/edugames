#!/usr/bin/env bash
# Cases for scripts/ci-scope.sh. Builds a throwaway repository under a temporary
# directory; it never touches this checkout or any database.
set -u

script="$(cd "$(dirname "$0")" && pwd)/ci-scope.sh"
failures=0

check() {
    local name="$1" expected="$2" actual="$3"
    if [ "$actual" = "$expected" ]; then
        printf 'ok   %s\n' "$name"
    else
        printf 'FAIL %s: expected %s, got %s\n' "$name" "$expected" "$actual"
        failures=$((failures + 1))
    fi
}

run() {
    bash "$script" "$@" 2>/dev/null | sed -n 's/^assets_only=//p'
}

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

cd "$tmp" || exit 1
git init -q .
git config user.email ci-scope@example.test
git config user.name 'ci scope'
mkdir -p public/images/games app/Services
printf 'seed\n' > public/images/games/.gitkeep
printf 'seed\n' > README.md
git add -A && git commit -q -m seed
base="$(git rev-parse HEAD)"

printf 'one\n' > public/images/games/one.webp
git add -A && git commit -q -m image
check 'a single catalogue image' true "$(run "$base" HEAD)"

printf 'two\n' > public/images/games/two.png
printf 'three\n' > public/images/games/three.svg
git add -A && git commit -q -m 'more images'
check 'several images of allowed types' true "$(run "$base" HEAD)"

printf 'code\n' > app/Services/Thing.php
git add -A && git commit -q -m code
check 'an image beside a PHP file' false "$(run "$base" HEAD)"

git reset -q --hard "$base"
mkdir -p public/images/games
printf 'x\n' > public/images/games/readme.txt
git add -A && git commit -q -m 'non-image under images'
check 'the non-image case has a diff to judge' 1 "$(git diff --name-only "$base" HEAD | wc -l)"
check 'a non-image file under public/images' false "$(run "$base" HEAD)"

git reset -q --hard "$base"
printf 'x\n' > public/build-asset.webp
git add -A && git commit -q -m 'image outside public/images'
check 'the outside-image case has a diff to judge' 1 "$(git diff --name-only "$base" HEAD | wc -l)"
check 'an image outside public/images' false "$(run "$base" HEAD)"

git reset -q --hard "$base"
check 'an empty diff' false "$(run "$base" HEAD)"

check 'an all-zero base ref' false "$(run 0000000000000000000000000000000000000000 HEAD)"
check 'an unknown base ref' false "$(run deadbeefdeadbeefdeadbeefdeadbeefdeadbeef HEAD)"
check 'a missing argument' false "$(run "$base")"

if [ "$failures" -eq 0 ]; then
    printf 'ci-scope: all cases passed\n'
    exit 0
fi

printf 'ci-scope: %d case(s) failed\n' "$failures"
exit 1
