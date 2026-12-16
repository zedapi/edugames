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
    if [ "$(bash "$script" "$@" 2>/dev/null | sed -n 's/^scope_class=//p')" = assets ]; then
        printf 'true\n'
    else
        printf 'false\n'
    fi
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
mkdir -p public/images/games app/Services lang/uz lang/ru deploy scripts \
    .github/workflows .github/ISSUE_TEMPLATE docs tests/Feature tests/Unit tests/browser
printf 'seed\n' > public/images/games/.gitkeep
printf 'seed\n' > public/images/games/seed.webp
printf 'seed\n' > README.md
printf 'seed\n' > LICENSE
printf 'seed\n' > .github/workflows/ci.yml
printf 'seed\n' > deploy/release.sh
printf 'seed\n' > scripts/thing.sh
# The value proof reads the working tree's tests/, so the fixture carries the two
# shapes it must catch: a fragment asserted by a test call, and a whole value a
# test holds outside one.
cat > tests/Feature/CopyTest.php <<'PHP'
<?php

it('shows the guest counter', function () {
    $this->get('/')->assertSee('Mehmonlar');
    $this->get('/ru')->assertSee('Gosti');
});
PHP
cat > tests/Unit/FixtureTest.php <<'PHP'
<?php

const SAMPLE = 'Toliq qiymat matni';
PHP
cat > tests/Unit/QuotedTest.php <<'PHP'
<?php

const QUOTED = 'Men o\'qiyman';
PHP

locale_uz() {
    cat > lang/uz/copy.php <<PHP
<?php

return [
    'title' => '$1',
    'nested' => [
        'one' => '$2',
    ],
    'guests' => '$3',
    'whole' => '$4',
];
PHP
}

locale_ru() {
    cat > lang/ru/copy.php <<PHP
<?php

return [
    'guests' => '$1',
];
PHP
}

locale_uz 'Sarlavha' 'Bir' 'Mehmonlar soni' 'Toliq qiymat matni'
locale_ru 'Gosti onlayn'
git add -A && git commit -q -m seed
base="$(git rev-parse HEAD)"

reset_to_base() { git reset -q --hard "$base"; }

printf 'one\n' > public/images/games/one.webp
git add -A && git commit -q -m image
check 'a single catalogue image' true "$(run "$base" HEAD)"
check 'a single catalogue image: class' assets "$(class "$base" HEAD)"
check 'the assets class skips the suites only' 'suites:true analysis:false' "$(contract "$base" HEAD)"

reset_to_base
git rm -q public/images/games/seed.webp
git commit -q -m 'delete an image'
check 'a deleted catalogue image' full "$(class "$base" HEAD)"

reset_to_base
git mv public/images/games/seed.webp public/images/games/renamed.webp
git commit -q -m 'rename an image'
check 'a renamed catalogue image' full "$(class "$base" HEAD)"

reset_to_base
printf 'changed\n' > README.md
git rm -q "$(git ls-files 'lang/**' | head -1)"
git commit -q -am 'delete a locale file beside a doc'
check 'a deletion beside a docs-class path' full "$(class "$base" HEAD)"

reset_to_base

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

reset_to_base
locale_uz 'Boshqa sarlavha' 'Bir' 'Mehmonlar soni' 'Toliq qiymat matni'
git add -A && git commit -q -m 'locale wording'
check 'a value no test mentions' locale "$(class "$base" HEAD)"
check 'the locale class skips the suites only' 'suites:true analysis:false' "$(contract "$base" HEAD)"

reset_to_base
locale_uz 'Sarlavha' 'Bir' 'Mehmonlar royxati' 'Toliq qiymat matni'
git add -A && git commit -q -m 'locale wording an assertion reads a fragment of'
check 'a changed value an assertion names a fragment of' full "$(class "$base" HEAD)"

reset_to_base
locale_uz 'Sarlavha' 'Bir' 'Mehmonlar soni' 'Butunlay boshqa matn'
git add -A && git commit -q -m 'locale wording a test holds whole'
check 'a changed value whose old text a test holds whole' full "$(class "$base" HEAD)"

reset_to_base
locale_ru 'Gosti sejchas'
git add -A && git commit -q -m 'russian locale wording an assertion reads'
check 'a non-uz locale value an assertion names' full "$(class "$base" HEAD)"

reset_to_base
sed -i "s/'one' => 'Bir'/'one' => 42/" lang/uz/copy.php
git add -A && git commit -q -m 'locale value that is not a string'
check 'a value that is not a string' full "$(class "$base" HEAD)"

reset_to_base
locale_uz 'Sarlavha' 'Bir' 'Mehmonlar soni' 'Toliq qiymat matni'
sed -i "s/    'whole' =>/    'subtitle' => 'Qoshimcha',\n    'whole' =>/" lang/uz/copy.php
git add -A && git commit -q -m 'locale key added'
check 'an added translation key' full "$(class "$base" HEAD)"

reset_to_base
sed -i "/'title' =>/d" lang/uz/copy.php
git add -A && git commit -q -m 'locale key removed'
check 'a removed translation key' full "$(class "$base" HEAD)"

reset_to_base
locale_uz 'Sarlavha' 'Bir' 'Mehmonlar soni' 'Toliq qiymat matni'
sed -i "s/'one' =>/'two' =>/" lang/uz/copy.php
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
locale_uz "Men o\\'qiyman" 'Bir' 'Mehmonlar soni' 'Toliq qiymat matni'
git add -A && git commit -q -m 'locale value with an apostrophe a test holds escaped'
check 'an apostrophe value a test holds PHP-escaped' full "$(class "$base" HEAD)"

reset_to_base
locale_uz "Sen o\\'qiysan" 'Bir' 'Mehmonlar soni' 'Toliq qiymat matni'
git add -A && git commit -q -m 'locale value with an apostrophe no test holds'
check 'an apostrophe value no test mentions' locale "$(class "$base" HEAD)"

reset_to_base
locale_uz 'Yana bir sarlavha' 'Bir' 'Mehmonlar soni' 'Toliq qiymat matni'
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
