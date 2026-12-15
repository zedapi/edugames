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

class() {
    bash "$script" "$@" 2>/dev/null | sed -n 's/^scope_class=//p'
}

contract() {
    bash "$script" "$@" 2>/dev/null | sed -n 's/^skip_suites=\(.*\)$/suites:\1/p;s/^skip_analysis=\(.*\)$/analysis:\1/p' | paste -sd' ' -
}

tmp="$(mktemp -d)"
trap 'rm -rf "$tmp"' EXIT

cd "$tmp" || exit 1
git init -q .
git config user.email ci-scope@example.test
git config user.name 'ci scope'
mkdir -p public/images/games app/Services lang/uz deploy scripts .github/workflows .github/ISSUE_TEMPLATE docs
printf 'seed\n' > public/images/games/.gitkeep
printf 'seed\n' > README.md
printf 'seed\n' > LICENSE
printf 'seed\n' > .github/workflows/ci.yml
printf 'seed\n' > deploy/release.sh
printf 'seed\n' > scripts/thing.sh
cat > lang/uz/copy.php <<'PHP'
<?php

return [
    'title' => 'Sarlavha',
    'nested' => [
        'one' => 'Bir',
    ],
];
PHP
git add -A && git commit -q -m seed
base="$(git rev-parse HEAD)"

reset_to_base() { git reset -q --hard "$base"; }

printf 'one\n' > public/images/games/one.webp
git add -A && git commit -q -m image
check 'a single catalogue image' true "$(run "$base" HEAD)"
check 'a single catalogue image: class' assets "$(class "$base" HEAD)"
check 'the assets class skips the suites only' 'suites:true analysis:false' "$(contract "$base" HEAD)"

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
check 'an empty diff: class' full "$(class "$base" HEAD)"
check 'an unresolvable base: class' full "$(class deadbeefdeadbeefdeadbeefdeadbeefdeadbeef HEAD)"
check 'the full class skips nothing' 'suites:false analysis:false' "$(contract "$base" HEAD)"

reset_to_base
mkdir -p app/Services
printf 'code\n' > app/Services/Thing.php
git add -A && git commit -q -m 'application code'
check 'the lone-PHP case has a diff to judge' 1 "$(git diff --name-only "$base" HEAD | wc -l)"
check 'a PHP source file alone' full "$(class "$base" HEAD)"

reset_to_base
printf 'prose\n' >> README.md
printf 'more prose\n' > docs/guide.md
git add -A && git commit -q -m docs
check 'markdown anywhere in the tree' docs "$(class "$base" HEAD)"
check 'the docs class skips the suites and the analysis' 'suites:true analysis:true' "$(contract "$base" HEAD)"
check 'the docs class is not the assets class' false "$(run "$base" HEAD)"

reset_to_base
printf 'terms\n' >> LICENSE
git add -A && git commit -q -m licence
check 'LICENSE alone' docs "$(class "$base" HEAD)"

reset_to_base
printf 'bug template\n' > .github/ISSUE_TEMPLATE/bug.md
git add -A && git commit -q -m template
check 'an issue template' docs "$(class "$base" HEAD)"

reset_to_base
printf 'step\n' >> deploy/release.sh
printf 'step\n' >> scripts/thing.sh
git add -A && git commit -q -m infra
check 'deploy and scripts together' infra "$(class "$base" HEAD)"
check 'the infra class skips the suites only' 'suites:true analysis:false' "$(contract "$base" HEAD)"

reset_to_base
printf 'job\n' >> .github/workflows/ci.yml
git add -A && git commit -q -m workflow
check 'a workflow file' full "$(class "$base" HEAD)"

reset_to_base
printf 'job\n' >> .github/workflows/ci.yml
printf 'step\n' >> scripts/thing.sh
git add -A && git commit -q -m 'workflow beside a script'
check 'a workflow beside a script it drives' full "$(class "$base" HEAD)"

reset_to_base
printf 'prose\n' >> README.md
printf 'step\n' >> scripts/thing.sh
git add -A && git commit -q -m 'docs beside infra'
check 'two non-full classes in one diff' full "$(class "$base" HEAD)"

locale_file() {
    cat > lang/uz/copy.php <<PHP
<?php

return [
$1];
PHP
}

reset_to_base
locale_file "    'title' => 'Boshqa sarlavha',
    'nested' => [
        'one' => 'Bir',
    ],
"
git add -A && git commit -q -m 'locale wording'
check 'a locale value change' locale "$(class "$base" HEAD)"
check 'the locale class skips the suites only' 'suites:true analysis:false' "$(contract "$base" HEAD)"

reset_to_base
locale_file "    'title' => 'Sarlavha',
    'subtitle' => 'Qo\'shimcha',
    'nested' => [
        'one' => 'Bir',
    ],
"
git add -A && git commit -q -m 'locale key added'
check 'an added translation key' full "$(class "$base" HEAD)"

reset_to_base
locale_file "    'nested' => [
        'one' => 'Bir',
    ],
"
git add -A && git commit -q -m 'locale key removed'
check 'a removed translation key' full "$(class "$base" HEAD)"

reset_to_base
locale_file "    'title' => 'Sarlavha',
    'nested' => [
        'two' => 'Bir',
    ],
"
git add -A && git commit -q -m 'nested locale key renamed'
check 'a renamed nested translation key' full "$(class "$base" HEAD)"

reset_to_base
printf '<?php\n\nreturn [\n    %s => 1,\n];\n' "'a'" > lang/uz/new.php
git add -A && git commit -q -m 'locale file added'
check 'an added locale file' full "$(class "$base" HEAD)"

reset_to_base
git rm -q lang/uz/copy.php && git commit -q -m 'locale file deleted'
check 'a deleted locale file' full "$(class "$base" HEAD)"

reset_to_base
printf '<?php\n\nreturn [ broken\n' > lang/uz/copy.php
git add -A && git commit -q -m 'locale file no longer parses'
check 'a locale file that does not parse' full "$(class "$base" HEAD)"

reset_to_base
locale_file "    'title' => 'Yana bir sarlavha',
    'nested' => [
        'one' => 'Bir',
    ],
"
git add -A && git commit -q -m 'locale wording for the php-less case'
stubs="$tmp/no-php"
mkdir -p "$stubs"
for bin in bash git grep mktemp rm sed cat sort paste; do
    target="$(command -v "$bin" 2>/dev/null)" && ln -sf "$target" "$stubs/$bin"
done
check 'the php-less case is a locale diff when php is there' locale "$(class "$base" HEAD)"
check 'no php on PATH' full "$(PATH="$stubs" class "$base" HEAD)"

if [ "$failures" -eq 0 ]; then
    printf 'ci-scope: all cases passed\n'
    exit 0
fi

printf 'ci-scope: %d case(s) failed\n' "$failures"
exit 1
