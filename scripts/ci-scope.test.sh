#!/usr/bin/env bash
# Cases for what decides how much of CI runs: scripts/ci-scope.sh and its map,
# scripts/ci-base.sh, scripts/ci-classify.sh, scripts/ci-browser-specs.sh and
# scripts/ci-night.sh. Builds throwaway repositories under a temporary directory;
# it never touches this checkout or any database. curl and npx are stubs on PATH,
# so no case reaches the network or starts a browser.
set -u

tree="$(cd "$(dirname "$0")/.." && pwd)"
script="$tree/scripts/ci-scope.sh"
map="$tree/scripts/ci-scope-map.tsv"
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
    bash "$script" "$@" 2>/dev/null | sed -n 's/^skip_\([a-z_]*\)=\(.*\)$/\1:\2/p' | paste -sd' ' -
}

reason() { bash "$script" "$@" 2>&1 >/dev/null | sed -n 's/^ci-scope: full run: //p'; }

field() {
    local name="$1"
    shift
    bash "$script" "$@" 2>/dev/null | sed -n "s/^$name=//p"
}

shards() { field browser_matrix "$@" | python3 -c 'import json, sys; print(*[row["shard"] for row in json.load(sys.stdin)["include"]], sep=",")'; }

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
printf 'seed\n' > deploy/thing.conf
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
    'seats' => '${5:-:count joy, :name}',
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
check 'the assets class skips the suites only' 'php:true browser:true analysis:false deploy_cases:true' "$(contract "$base" HEAD)"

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
check 'the full class skips nothing' 'php:false browser:false analysis:false deploy_cases:false' "$(contract "$base" HEAD)"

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
check 'the docs class skips the suites and the analysis' 'php:true browser:true analysis:true deploy_cases:true' "$(contract "$base" HEAD)"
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
printf 'step\n' >> deploy/thing.conf
printf 'step\n' >> scripts/thing.sh
git add -A && git commit -q -m infra
check 'deploy and scripts together' infra "$(class "$base" HEAD)"
check 'the infra class skips the suites and runs the release cases' 'php:true browser:true analysis:false deploy_cases:false' "$(contract "$base" HEAD)"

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
check 'scripts beside another class' full "$(class "$base" HEAD)"
check 'scripts beside another class: the reason' 1 "$(reason "$base" HEAD | grep -c 'a mixed diff')"

reset_to_base
printf '<?php\n\n$conf = "deploy/thing.conf";\n' > tests/Unit/ProxyTest.php
git add -A && git commit -q -m 'a test that reads a proxy file'
proxy="$(git rev-parse HEAD)"
printf 'rule\n' >> deploy/thing.conf
git commit -q -am 'the proxy file'
check 'a deploy file a skipped test reads' full "$(class "$proxy" HEAD)"

for decider in scripts/ci-scope.sh scripts/ci-scope.test.sh scripts/ci-scope-map.tsv scripts/ci-base.sh scripts/ci-classify.sh \
    scripts/ci-browser-specs.sh scripts/ci-night.sh scripts/ci-local.sh scripts/verify-check-runs.sh \
    scripts/verify-check-runs.test.sh deploy/release.sh deploy/release.test.sh; do
    reset_to_base
    printf 'step\n' >> "$decider"
    git add -A && git commit -q -m decider
    check "what decides is never cheap: $decider" full "$(class "$base" HEAD)"
done

reset_to_base
locale_uz 'Boshqa sarlavha' 'Bir' 'Mehmonlar soni' 'Toliq qiymat matni'
printf 'prose\n' >> README.md
printf 'one\n' > public/images/games/one.webp
git add -A && git commit -q -m 'wording, a document and a picture'
check 'wording beside a document and a picture' locale "$(class "$base" HEAD)"

mkdir -p app/Support
printf 'code\n' > app/Support/SearchText.php
git add -A && git commit -q -m 'and a server file'
check 'wording no test reads beside a server file' server "$(class "$base" HEAD)"

reset_to_base
mkdir -p app/Support
printf 'code\n' > app/Support/SearchText.php
locale_uz 'Sarlavha' 'Bir' 'Mehmonlar royxati' 'Toliq qiymat matni'
git add -A && git commit -q -m 'a server file beside asserted wording'
check 'wording a test reads beside a server file' full "$(class "$base" HEAD)"

reset_to_base
mkdir -p app/Support
printf 'code\n' > app/Support/SearchText.php
sed -i "/'title' =>/d" lang/uz/copy.php
git add -A && git commit -q -m 'a server file beside a lost key'
check 'a lost translation key beside a server file' full "$(class "$base" HEAD)"

reset_to_base
locale_uz 'Boshqa sarlavha' 'Bir' 'Mehmonlar soni' 'Toliq qiymat matni'
git add -A && git commit -q -m 'locale wording'
check 'a value no test mentions' locale "$(class "$base" HEAD)"
check 'the locale class skips the suites only' 'php:true browser:true analysis:false deploy_cases:true' "$(contract "$base" HEAD)"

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

for change in 'dropped|:count orin' 'added|:count orin, :name, :date' 'renamed|:count orin, :nick' 'doubled|:count orin, :name :name'; do
    reset_to_base
    locale_uz 'Sarlavha' 'Bir' 'Mehmonlar soni' 'Toliq qiymat matni' "${change#*|}"
    git add -A && git commit -q -m 'a placeholder moves'
    check "a placeholder ${change%%|*}" 'lang/uz/copy.php changes a :placeholder of a translation value' "$(reason "$base" HEAD)"
done
reset_to_base
locale_uz 'Sarlavha' 'Bir' 'Mehmonlar soni' 'Toliq qiymat matni' ':name, 12:30 da :count orin'
git add -A && git commit -q -m 'the same placeholders in another order'
check 'the same placeholders in another order' locale "$(class "$base" HEAD)"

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
check 'no php on PATH' 'no php on PATH to compare locale key sets' "$(PATH="$stubs" bash "$script" "$base" HEAD 2>&1 >/dev/null | sed -n 's/^ci-scope: full run: //p')"

# --- one game or page, and server areas ---------------------------------------
# The real specs, their support files and the real config, so a choice is judged
# against what CI would run.

mkdir -p "$tmp/pages/tests/browser" && cd "$tmp/pages" || exit 1
git init -q .
git config user.email ci-scope@example.test
git config user.name 'ci scope'
(cd "$tree/tests/browser" && find . -name '*.spec.*js' -o -name playwright.config.js -o -path './support/*' -name '*.mjs') | while IFS= read -r file; do
    mkdir -p "tests/browser/${file%/*}"
    cp "$tree/tests/browser/$file" "tests/browser/$file"
done
printf 'seed\n' > README.md
git add -A && git commit -q -m seed
base="$(git rev-parse HEAD)"

touching() {
    local file
    reset_to_base
    for file in "$@"; do
        mkdir -p "$(dirname "$file")"
        printf '\n// touched\n' >> "$file"
    done
    git add -A && git commit -q -m "touch $*"
}

class_of() { touching "$@"; class "$base" HEAD; }
row_of() { awk -F'\t' -v surface="$1" '$1 == "specs" && $2 == surface { print $3 }' "$map" | tr ' ' '\n' | LC_ALL=C sort | paste -sd' ' -; }
chosen_of() { field specs_chromium "$@" | tr ' ' '\n' | LC_ALL=C sort | paste -sd' ' -; }

touching app/Support/SearchText.php tests/Feature/SearchTest.php tests/Unit/TextTest.php
check 'server files and ordinary tests' server "$(class "$base" HEAD)"
check 'the server class runs the PHP suite and no browser' 'php:false browser:true analysis:false deploy_cases:true' "$(contract "$base" HEAD)"
check 'a run without browser cases keeps one machine' none "$(shards "$base" HEAD)"

# Everything the owner named, and what decides or feeds the suites.
for path in app/Services/Billing/PlanCatalog.php app/Http/Controllers/Billing/CheckoutController.php app/Models/User.php \
    app/Services/Organizations/OrganizationService.php app/Http/Controllers/Auth/LoginController.php app/Policies/GameContentSetPolicy.php \
    app/Http/Middleware/SetSecurityHeaders.php app/Providers/AppServiceProvider.php app/Filament/Pages/LiveBroadcast.php \
    app/Services/Games/GameProjectionService.php app/Services/Games/GameContentService.php app/Services/Games/GuestRoundQuota.php \
    app/Services/Games/TugOfWarRoundService.php app/Services/Games/FreeGameLeaderboardService.php app/Services/Games/GamePlayStatsService.php \
    app/Http/Controllers/GameHubController.php app/Http/Controllers/MyGamesController.php app/Http/Requests/Games/Concerns/ValidatesGroupingContent.php \
    app/Http/Controllers/LibraryCoverThumbnailController.php app/Services/Library/LibraryCatalogueService.php \
    app/Http/Controllers/LessonRatingController.php app/Services/Lessons/LessonRatings.php app/Http/Controllers/Api/V1/BlogReactionController.php \
    app/Http/Requests/Materials/GenerateTopicRequest.php app/Jobs/RunAiMaterialGeneration.php \
    app/Services/Materials/CrosswordGeneratorService.php app/Services/Materials/OpenAiResponseService.php \
    app/Services/Live/LiveShow.php app/Services/Chess/ChessService.php app/Services/Games/Projection/ProjectionPolicy.php \
    app/Http/Controllers/GamePlayController.php app/Services/Search/SearchService.php app/Console/Kernel.php \
    routes/web.php config/app.php bootstrap/app.php database/migrations/2027_01_01_000000_x.php composer.json composer.lock package.json \
    package-lock.json vite.config.js phpunit.xml .env.example realtime/online-game-server.cjs tests/TestCase.php tests/Pest.php \
    tests/Support/Thing.php tests/Feature/Billing/CheckoutSupport.php tests/Feature/GamePlayPagesRenderTest.php \
    tests/browser/playwright.config.js tests/browser/support/online-tug-layout.mjs tests/browser/support/maths-lesson.fixture.json \
    resources/js/app.js resources/js/lib/thing.js resources/js/components/result-window.js resources/css/app.css \
    resources/css/library.css resources/views/layouts/app.blade.php resources/views/components/section-page.blade.php \
    resources/free-games/shared/game.js resources/free-games/mental-arithmetic/generator.js resources/true-false/effects.js resources/views/pages/pricing.blade.php a-new-file; do
    check "everything runs for $path" full "$(class_of "$path")"
done

touching resources/js/true-false.js
check 'one game' surface "$(class "$base" HEAD)"
check 'one game chooses the specs of its row' "$(row_of true-false)" "$(chosen_of "$base" HEAD)"
check 'one game runs the PHP suite and the browser' 'php:false browser:false analysis:false deploy_cases:true' "$(contract "$base" HEAD)"
check 'one game needs no second engine' '' "$(field specs_webkit "$base" HEAD)$(field specs_grouping_webkit "$base" HEAD)$(field specs_grouping_firefox "$base" HEAD)"
check 'the machines hold every chosen spec once' "$(row_of true-false)" "$(field browser_matrix "$base" HEAD | python3 -c 'import json, sys; print(*sorted(s for row in json.load(sys.stdin)["include"] for s in row["specs"].split()))')"

touching app/Services/Home/HomeCardDeal.php
check 'the code of the home cards runs the specs of the home page' "$(row_of home)" "$(chosen_of "$base" HEAD)"

touching resources/js/grouping/index.js
check 'the grouping game goes to both second engines' 'chosen grouping-webkit,chosen grouping-firefox' "$(shards "$base" HEAD | tr ',' '\n' | grep grouping | paste -sd, -)"
check 'the second engines get the tagged specs' "$(cd "$tree/tests/browser" && grep -l '@engines' grouping-play*.spec.js | LC_ALL=C sort | paste -sd' ' -)" "$(field specs_grouping_firefox "$base" HEAD | tr ' ' '\n' | LC_ALL=C sort | paste -sd' ' -)"

touching resources/views/pages/faq.blade.php
check 'a page no spec opens' 'surface none' "$(class "$base" HEAD) $(shards "$base" HEAD)"
check 'a page no spec opens runs the PHP suite' 'php:false browser:true analysis:false deploy_cases:true' "$(contract "$base" HEAD)"

touching resources/views/pages/faq.blade.php resources/js/jeopardy.js app/Support/SearchText.php README.md public/images/games/a.webp
check 'a page, a game, a server file, a document and a picture' surface "$(class "$base" HEAD)"
check 'the mixture runs the specs of the game' "$(row_of jeopardy)" "$(chosen_of "$base" HEAD)"
check 'a game beside a shared script' full "$(class_of resources/js/jeopardy.js resources/js/app.js)"
check 'a game beside a script of deploy' full "$(class_of resources/js/jeopardy.js scripts/thing.sh)"

touching tests/browser/tug-setup-buttons.spec.js
check 'a changed spec runs itself' 'surface tug-setup-buttons.spec.js' "$(class "$base" HEAD) $(field specs_chromium "$base" HEAD)"
touching tests/browser/grouping-play-care.spec.js
check 'a changed grouping spec runs in three engines' 'chosen 1 of 1,chosen grouping-webkit,chosen grouping-firefox' "$(shards "$base" HEAD)"
touching tests/browser/online-tug-turn.spec.js
check 'a tag from the support file counts' 'chosen 1 of 1,chosen webkit' "$(shards "$base" HEAD)"
check 'a spec CI does not run' full "$(class_of tests/browser/pricing/pricing.spec.js)"
check 'the lone spec CI does not run' full "$(class_of tests/browser/blog-compact.spec.js)"
check 'a spec with a name a shell could read' full "$(class_of 'tests/browser/a$(id).spec.js')"

reset_to_base
git rm -q tests/browser/jeopardy-sideways.spec.js && git commit -q -m 'a spec is gone'
gone="$(git rev-parse HEAD)"
mkdir -p resources/js && printf 'x\n' > resources/js/jeopardy.js
git add -A && git commit -q -m 'the game'
check 'the map names a spec the commit does not hold' full "$(class "$gone" HEAD)"

check 'a full run is the eighteen shards of today' '1,2,3,4,5,6,7,8,9,10,11,12,13,14,15,16,17,18' "$(shards --full)"
check 'the tested-tree class skips everything that is gated' 'php:true browser:true analysis:true deploy_cases:true' "$(contract --tested-tree)"
check 'the tested-tree class' 'tested-tree none' "$(class --tested-tree) $(shards --tested-tree)"

mkdir -p "$tmp/no-map" && cp "$script" "$tmp/no-map/ci-scope.sh"
touching README.md
check 'no map beside the classifier' scope_class=full "$(bash "$tmp/no-map/ci-scope.sh" "$base" HEAD 2>/dev/null | head -1)"

# --- the map against this tree -------------------------------------------------

map_faults="$(cd "$tree" && python3 - "$map" <<'PY'
import fnmatch, os, re, sys

faults, pages, specs, server = [], {}, {}, []
for number, line in enumerate(open(sys.argv[1], encoding="utf-8"), 1):
    line = line.rstrip("\n")
    if not line or line.startswith("#"):
        continue
    cells = line.split("\t")
    if cells[0] not in ("server", "page", "specs", "seconds") or len(cells) != 3:
        faults.append(f"line {number} is not a row")
    elif cells[0] == "server":
        server.append(cells[2])
    elif cells[0] == "page":
        pages.setdefault(cells[1], []).append(cells[2])
    elif cells[0] == "specs":
        if cells[1] in specs:
            faults.append(f"{cells[1]} has two spec rows")
        specs[cells[1]] = [] if cells[2] == "-" else cells[2].split()
    elif not os.path.isfile("tests/browser/" + cells[1]):
        faults.append(f"seconds of a missing spec {cells[1]}")

tree = [os.path.join(folder, name) for top in ("app", "resources") for folder, _, names in os.walk(top) for name in names]
owners = {}
for pattern in server:
    if not any(fnmatch.fnmatchcase(path, pattern) for path in tree):
        faults.append(f"no file matches {pattern}")
for surface, patterns in pages.items():
    if surface not in specs:
        faults.append(f"{surface} has no spec row")
    for pattern in patterns:
        found = [path for path in tree if fnmatch.fnmatchcase(path, pattern)]
        if not found:
            faults.append(f"no file matches {pattern}")
        for path in found:
            owners.setdefault(path, set()).add(surface)
for surface in specs:
    if surface not in pages:
        faults.append(f"{surface} has no path")

config = open("tests/browser/playwright.config.js", encoding="utf-8").read()
ignored = re.findall(r"'([^']+)'", re.search(r"testIgnore: \[(.*?)\]", config).group(1))
in_ci = [os.path.relpath(os.path.join(folder, name), "tests/browser") for folder, _, names in os.walk("tests/browser") for name in names if re.search(r"\.spec\.m?js$", name)]
in_ci = [spec for spec in in_ci if not any(fnmatch.fnmatchcase(spec, pattern.replace("**", "*")) for pattern in ignored)]
for surface, names in specs.items():
    for name in names:
        if name not in in_ci:
            faults.append(f"{surface} names {name}, which CI does not run")

# The classifier knows these projects by name; another project or match needs it changed too.
projects = re.findall(r"\{ name: '([^']+)'(?:, testMatch: \[([^\]]*)\], grep: /([^/]+)/)?", config)
known = [("chromium", "", ""), ("grouping-webkit", "'grouping-play*.spec.js'", "@engines"), ("grouping-firefox", "'grouping-play*.spec.js'", "@engines"), ("webkit", "'live-broadcast-hide.spec.js', 'online-tug-*.spec.js'", "@turn")]
if projects != known:
    faults.append("the Playwright projects are not the ones the classifier knows")

# A spec that reads a mapped file by name must be in the row of that file.
bodies = {spec: open("tests/browser/" + spec, encoding="utf-8").read() for spec in in_ci}
for path, surfaces in owners.items():
    chosen = {spec for surface in surfaces for spec in specs.get(surface, [])}
    for spec, body in bodies.items():
        if spec not in chosen and re.search(re.escape(path) + r"(?![\w.-])", body):
            faults.append(f"{spec} reads {path} and is not in its row")

# A script or style in the map belongs to one game or page: nothing outside its surface loads it.
for path in tree:
    # The layout of the board view is only the lessons', and a change of any layout is a full run.
    if path == "resources/views/layouts/lesson-present.blade.php":
        continue
    if not path.startswith("resources/") or not path.endswith((".php", ".js", ".mjs", ".css")):
        continue
    body = open(path, encoding="utf-8", errors="replace").read()
    named = set(re.findall(r"resources/[\w./-]+\.(?:js|mjs|css)", body))
    if not path.endswith(".php"):
        named |= {os.path.normpath(os.path.join(os.path.dirname(path), name)) for name in re.findall(r"""(?:from|import)\s*\(?\s*(?:url\()?['"](\.[^'"]+)['"]""", body)}
    for target in named & set(owners):
        wanted = {spec for surface in owners.get(path, ()) for spec in specs.get(surface, [])}
        reached = {spec for surface in owners[target] for spec in specs.get(surface, [])}
        if path not in owners or not (owners[path] & owners[target] or wanted <= reached):
            faults.append(f"{path} loads {target} from outside its surface")
print("\n".join(sorted(set(faults))))
PY
)" || map_faults="${map_faults:-the map check did not run}"
check 'every row of the map holds in this tree' '' "$map_faults"
check 'the map holds nothing that is always a full run' '' "$(awk -F'\t' '$1 == "server" || $1 == "page" { print $3 }' "$map" \
    | grep -iE '/(billing|payment|checkout|subscription|organizations?|auth|policies|middleware|providers|live|chess|filament|models)/|resources/(js/(app\.js|lib/|components/)|css/app\.css)|/layouts/|/shared/')"

# --- the base a push is compared with ------------------------------------------

bin="$tmp/bin"
mkdir -p "$bin"
cat > "$bin/curl" <<'STUB'
#!/usr/bin/env bash
cat > /dev/null
printf '%s\n' "$*" >> "$API_FILES/calls"
for argument in "$@"; do
    case "$argument" in https://*) url="$argument" ;; esac
done
rest="${url#*/commits/}"
case "$url" in
    */commits/*/check-runs*filter=all*) name="all-${rest%%/*}"; [ -s "$API_FILES/$name" ] || name="checks-${rest%%/*}" ;;
    */commits/*/check-runs*) name="checks-${rest%%/*}" ;;
    */commits/*/pulls*) name=pulls ;;
    */workflows/ci.yml/runs*) name=runs ;;
    */actions/runs/*/jobs*) name=jobs ;;
    */dispatches) name=dispatch ;;
esac
[ -s "$API_FILES/$name" ] || exit 22
cat "$API_FILES/$name"
STUB
chmod +x "$bin/curl"

# "#2" starts the check suite, which is the workflow run, of the names after it.
checks() {
    python3 - "$@" <<'PY'
import json, sys
runs, suite = [], 1
for item in sys.argv[1:]:
    if item.startswith("#"):
        suite = int(item[1:])
        continue
    name, _, state = item.partition("=")
    status, conclusion = ("in_progress", None) if state == "running" else ("completed", state or "success")
    runs.append({"id": len(runs) + 1, "name": name, "status": status, "conclusion": conclusion, "check_suite": {"id": suite}})
print(json.dumps({"total_count": len(runs), "check_runs": runs}))
PY
}
four='deploy-artefacts checks browser tests'
green() { checks scope deploy-artefacts checks 'browser-shard (1)' browser 'tests-shard (1)' tests "$@"; }
green_pull() { checks 'scope (pull request)' deploy-artefacts checks 'browser-shard (1)' browser 'tests-shard (1)' tests "$@"; }
gate() { PATH="$bin:$PATH" GITHUB_TOKEN=stub bash "$tree/scripts/verify-check-runs.sh" "$1" > /dev/null 2>&1; echo $?; }

pull() {
    python3 - "$@" <<'PY'
import json, sys
merge, head, repo, base = sys.argv[1:5]
print(json.dumps([{"merged_at": "2027-01-01T00:00:00Z", "merge_commit_sha": merge,
    "base": {"ref": base, "repo": {"full_name": "zedapi/edugames"}},
    "head": {"sha": head, "repo": {"full_name": repo} if repo else None}}]))
PY
}

mkdir -p "$tmp/line" && cd "$tmp/line" || exit 1
git init -q .
git config user.email ci-scope@example.test
git config user.name 'ci scope'
printf 'a\n' > a && git add -A && git commit -q -m old
old="$(git rev-parse HEAD)"
printf 'b\n' > b && git add -A && git commit -q -m parent
parent="$(git rev-parse HEAD)"
git checkout -q -b change
printf 'c\n' > c && git add -A && git commit -q -m change
head="$(git rev-parse HEAD)"
git checkout -q -b line "$parent"
git merge -q --no-ff -m merge change
merge="$(git rev-parse HEAD)"

proof() {
    env PATH="$bin:$PATH" GITHUB_REPOSITORY=zedapi/edugames GITHUB_TOKEN=stub RELEASE_GITHUB_TOKEN= EVENT_NAME=push REF=refs/heads/main SHA="$merge" INPUT_BASE= "$@" \
        bash "$tree/scripts/ci-base.sh" 2>/dev/null | paste -sd' ' -
}
nothing='base= tested_tree=false'
compared="base=$parent tested_tree=false"
# A new set of answers for each group; an empty file is an API error.
settle() {
    API_FILES="$(mktemp -d "$tmp/api.XXXXXX")"
    api="$API_FILES"
    export API_FILES
    green > "$api/checks-$parent"
    green_pull > "$api/checks-$head"
    checks proved-base=running > "$api/checks-$merge"
    pull "$merge" "$head" zedapi/edugames main > "$api/pulls"
}

settle
check 'the same files, green on the pull request' "base=$parent tested_tree=true" "$(proof)"
green tests=failure > "$api/checks-$parent"
check 'a red first parent' "$nothing" "$(proof)"
green browser=skipped > "$api/checks-$parent"
check 'a first parent whose browser job was skipped' "$nothing" "$(proof)"
green 'browser-shard (2)=running' > "$api/checks-$parent"
check 'a first parent with a second run under way' "$nothing" "$(proof)"
printf 'not json' > "$api/checks-$parent"
check 'an unreadable first parent' "$nothing" "$(proof)"
: > "$api/checks-$parent"
check 'an API error for the first parent' "$nothing" "$(proof)"

settle
pull "$merge" "$head" someone/edugames main > "$api/pulls"
check 'a merged fork is classified and never taken as tested' "$compared" "$(proof)"
pull "$merge" "$head" '' main > "$api/pulls"
check 'a deleted fork is not this repository' "$compared" "$(proof)"
pull "$merge" "$head" zedapi/edugames release > "$api/pulls"
check 'a pull request into another branch' "$compared" "$(proof)"
pull "$old" "$head" zedapi/edugames main > "$api/pulls"
check 'a pull request that made another commit' "$compared" "$(proof)"
pull "$merge" "$head" zedapi/edugames main | sed 's/"merged_at": "[^"]*"/"merged_at": null/' > "$api/pulls"
check 'a pull request that was not merged' "$compared" "$(proof)"
printf '[]' > "$api/pulls"
check 'no pull request at all' "$compared" "$(proof)"
printf '{"message": "odd"}' > "$api/pulls"
check 'an odd answer about pull requests' "$nothing" "$(proof)"
printf '[{"merged_at": "x"}]' > "$api/pulls"
check 'a pull request without its fields' "$nothing" "$(proof)"
: > "$api/pulls"
check 'an API error for the pull request' "$nothing" "$(proof)"

settle
# shellcheck disable=SC2086
{
green > "$api/checks-$head"
check 'a head tested before pull request runs had a mark' "base=$parent tested_tree=true" "$(proof)"
green_pull tests=failure > "$api/checks-$head"
check 'a red pull request head' "$compared" "$(proof)"
green_pull tests=failure tests > "$api/checks-$head"
check 'a head with a red run beside the green one' "$compared" "$(proof)"
green_pull 'browser-shard (2)=running' > "$api/checks-$head"
check 'a head with a second run under way' "$compared" "$(proof)"
green_pull browser=skipped > "$api/checks-$head"
check 'a head whose browser job was skipped' "$compared" "$(proof)"
checks 'scope (another branch)' $four > "$api/checks-$head"
check 'a head tested only against another branch' "$compared" "$(proof)"
green_pull '#2' 'scope (another branch)' browser=failure > "$api/checks-$head"
check 'a run into another branch does not count, red or green' "base=$parent tested_tree=true" "$(proof)"
green_pull '#2' scope $four browser=failure > "$api/checks-$head"
check 'a head with a red dispatched run' "$compared" "$(proof)"

settle
green_pull > "$api/checks-$parent"
check 'a first parent with a pull request run only' "$nothing" "$(proof)"
check 'the gate refuses a commit with a pull request run only' 1 "$(gate "$parent")"
checks scope deploy-artefacts checks browser=failure tests '#2' 'scope (pull request)' $four > "$api/checks-$parent"
check 'a red first parent behind a newer green pull request run' "$nothing" "$(proof)"
check 'the gate refuses a red commit behind a newer green pull request run' 1 "$(gate "$parent")"
green '#2' 'scope (pull request)' browser=failure tests=running > "$api/checks-$parent"
check 'a pull request run says nothing about a proved first parent' "base=$parent tested_tree=true" "$(proof)"
check 'the gate accepts a green commit with a newer red pull request run' 0 "$(gate "$parent")"
green 'browser-shard (2)=running' '#2' 'browser-shard (2)' > "$api/checks-$parent"
check 'a first parent with an older run still under way behind a newer green one' "$nothing" "$(proof)"
green 'browser-shard (1)=failure' > "$api/checks-$parent"
check 'a first parent whose newest shard is red' "$nothing" "$(proof)"
green 'browser-shard (1)=failure' 'browser-shard (1)' > "$api/checks-$parent"
check 'a first parent whose red shard was run again' "base=$parent tested_tree=true" "$(proof)"
}

settle
checks tests=failure tests proved-base=running > "$api/all-$merge"
check 'a second run of a commit that was red' "$nothing" "$(proof)"
checks proved-base=running | sed 's/"total_count": 1/"total_count": 2/' > "$api/all-$merge"
check 'a history of the commit itself that has a second page' "$nothing" "$(proof)"
: > "$api/all-$merge"
: > "$api/checks-$merge"
check 'an unreadable history of the commit itself' "$nothing" "$(proof)"

settle
check 'no token' "$nothing" "$(proof GITHUB_TOKEN=)"
check 'a push to another branch' "$nothing" "$(proof REF=refs/heads/release)"
check 'an unknown event' "$nothing" "$(proof EVENT_NAME=schedule)"
checks proved-base=running > "$api/checks-$old"
check 'a commit without a parent' "$nothing" "$(proof SHA="$old")"

printf 'd\n' > d && git add -A && git commit -q --amend -m 'a merge with more in it'
more="$(git rev-parse HEAD)"
checks proved-base=running > "$api/checks-$more"
pull "$more" "$head" zedapi/edugames main > "$api/pulls"
check 'a merge with other files than its head' "$compared" "$(proof SHA="$more")"

behind="$(git commit-tree "$(git rev-parse "$merge^{tree}")" -p "$old" -m behind)"
green > "$api/checks-$behind"
pull "$merge" "$behind" zedapi/edugames main > "$api/pulls"
check 'the same files on a head that did not hold the first parent' "$compared" "$(proof)"

settle
given() { proof EVENT_NAME=workflow_dispatch INPUT_BASE="$1"; }
green > "$api/checks-$old"
green > "$api/checks-$behind"
check 'a dispatch without a base' "$nothing" "$(given '')"
check 'a dispatch with a proved ancestor' "base=$old tested_tree=false" "$(given "$old")"
check 'a dispatch with a commit that is no ancestor' "$nothing" "$(given "$behind")"
git branch abcdef12 "$old"
green > "$api/checks-abcdef12"
check 'a dispatch with a branch name that looks like a sha' "$nothing" "$(given abcdef12)"
check 'a dispatch with shell text' "$nothing" "$(given '$(touch pwned)')"
check 'the shell text was not run' no "$([ -e pwned ] && echo yes || echo no)"
check 'a dispatch with an unknown commit' "$nothing" "$(given deadbeefdeadbeefdeadbeefdeadbeefdeadbeef)"
green tests=failure > "$api/checks-$old"
check 'a dispatch with a red base' "$nothing" "$(given "$old")"
green_pull > "$api/checks-$old"
check 'a dispatch with a base only a pull request run tested' "$nothing" "$(given "$old")"

# --- the scope job --------------------------------------------------------------

mkdir -p "$tmp/job/scripts" "$tmp/job/tests" "$tmp/runner" && cd "$tmp/job" || exit 1
git init -q .
git config user.email ci-scope@example.test
git config user.name 'ci scope'
cp "$script" "$map" "$tree/scripts/ci-classify.sh" scripts/
printf 'seed\n' > README.md
printf 'seed\n' > tests/seed
git add -A && git commit -q -m seed
first="$(git rev-parse HEAD)"
judge() { env RUNNER_TEMP="$tmp/runner" TESTED_TREE= "$@" bash scripts/ci-classify.sh 2>/dev/null | sed -n 's/^scope_class=//p'; }

printf 'prose\n' >> README.md && git commit -q -am prose
check 'the scope job classifies against a proved base' docs "$(judge BASE="$first")"
check 'the scope job without a base' full "$(judge BASE=)"
check 'the scope job with a tested tree' tested-tree "$(judge BASE="$first" TESTED_TREE=true)"
check 'a tested tree is the word true only' full "$(judge BASE= TESTED_TREE=yes)"

sed -i 's/^DECIDER_PATTERN=.*/DECIDER_PATTERN="^nothing$"/' scripts/ci-scope.sh
git commit -q -am 'a classifier that no longer guards itself'
check 'a changed classifier is judged by the one before it' full "$(judge BASE="$(git rev-parse HEAD~1)")"
check 'the changed one would have called itself cheap' infra "$(bash scripts/ci-scope.sh HEAD~1 HEAD 2>/dev/null | sed -n 's/^scope_class=//p')"
cp "$script" scripts/ci-scope.sh
sed -i 's/skip_php=%s/skip_suites=%s/' scripts/ci-scope.sh
git commit -q -am 'a classifier with other names'
other="$(git rev-parse HEAD)"
cp "$script" scripts/ci-scope.sh
git commit -q -am 'the real one again'
again="$(git rev-parse HEAD)"
printf 'more\n' >> README.md && git commit -q -am more
check 'the real one again judges' docs "$(judge BASE="$again")"
git checkout -q "$other" && cp "$script" scripts/ci-scope.sh && printf 'more\n' >> README.md && git commit -q -m prose README.md
check 'a base whose classifier answers in another form' full "$(judge BASE="$other")"
git checkout -q -f "$again" && git rm -q --cached scripts/ci-scope-map.tsv && git commit -q -m 'no map'
bare="$(git rev-parse HEAD)"
printf 'even more\n' >> README.md && git commit -q -am 'more prose'
check 'a base without a map' full "$(judge BASE="$bare")"

# --- the chosen specs -----------------------------------------------------------

mkdir -p "$tmp/specs/scripts" "$tmp/specs/tests/browser" && cd "$tmp/specs" || exit 1
cp "$tree/scripts/ci-browser-specs.sh" scripts/
touch tests/browser/one.spec.js tests/browser/two.spec.js tests/browser/empty.spec.js
cat > "$bin/npx" <<'STUB'
#!/usr/bin/env bash
printf '%s\n' "$*" >> "$NPX_CALLS"
case "$*" in
    *--list*empty.spec.js) echo 'Error: No tests found'; exit 1 ;;
    *--list*) exit 0 ;;
esac
exit "${NPX_RESULT:-0}"
STUB
chmod +x "$bin/npx"
export NPX_CALLS="$tmp/npx"
specs() { : > "$NPX_CALLS"; PATH="$bin:$PATH" bash scripts/ci-browser-specs.sh "$@" > /dev/null 2>&1; echo $?; }
started() { grep -cv -- --list "$NPX_CALLS"; }

check 'the chosen specs run' '0 1' "$(specs chromium one.spec.js two.spec.js) $(started)"
check 'they run by name, without a shard' 'playwright test --config=tests/browser/playwright.config.js --project=chromium tests/browser/one.spec.js tests/browser/two.spec.js' "$(grep -v -- --list "$NPX_CALLS")"
check 'a red spec is a red job' 7 "$(NPX_RESULT=7 specs chromium one.spec.js)"
check 'a spec without a case in the project' '1 0' "$(specs webkit one.spec.js empty.spec.js) $(started)"
check 'no spec at all' '1 0' "$(specs chromium) $(started)"
check 'a spec that does not exist' '1 0' "$(specs chromium one.spec.js three.spec.js) $(started)"
check 'an option in place of a spec' '1 0' "$(specs chromium --pass-with-no-tests) $(started)"
check 'a project the script does not know' '1 0' "$(specs firefox one.spec.js) $(started)"

# --- the night -------------------------------------------------------------------

settle
night() {
    : > "$api/calls"
    env PATH="$bin:$PATH" GITHUB_REPOSITORY=zedapi/edugames GITHUB_TOKEN=stub SHA="$merge" "$@" bash "$tree/scripts/ci-night.sh" > /dev/null 2>&1
    printf '%s %s\n' "$?" "$(grep -c '/dispatches' "$api/calls")"
}
printf '{}' > "$api/dispatch"
printf '{"workflow_runs": [{"id": 5, "head_branch": "main", "event": "push"}]}' > "$api/runs"
printf '{"jobs": [{"name": "browser-shard (18)", "conclusion": "success"}]}' > "$api/jobs"
check 'a commit with a green full run is left alone' '0 0' "$(night)"
printf '{"jobs": [{"name": "browser-shard (none)", "conclusion": "success"}]}' > "$api/jobs"
check 'a commit with a cheap run gets a full one' '0 1' "$(night)"
check 'the night asks for everything' 1 "$(grep '/dispatches' "$api/calls" | grep -cF -- '-d {"ref":"main"}')"
printf '{"jobs": [{"name": "browser-shard (18)", "conclusion": "success"}]}' > "$api/jobs"
for other in 'release push' 'main pull_request'; do
    read -r branch event <<<"$other"
    printf '{"workflow_runs": [{"id": 5, "head_branch": "%s", "event": "%s"}]}' "$branch" "$event" > "$api/runs"
    check "a green full run of $branch by $event does not count" '0 1' "$(night)"
done
printf '{"workflow_runs": []}' > "$api/runs"
check 'a commit without a green run gets a full one' '0 1' "$(night)"
printf '{"total_count": 71, "check_runs": []}' > "$api/checks-$merge"
check 'a commit near the hundred check-runs gets none' '1 0' "$(night)"
checks scope > "$api/checks-$merge"
printf 'odd' > "$api/runs"
check 'an unreadable list of runs' '1 0' "$(night)"
check 'a night without a token' '1 0' "$(night GITHUB_TOKEN=)"

mkdir -p "$tmp/local/scripts" "$tmp/local-bin" && cd "$tmp/local" || exit 1
git init -q .
cp "$tree/scripts/ci-local.sh" scripts/
printf '#!/usr/bin/env bash\nprintf "%%s\\n" "$*" >> "$PHP_CALLS"\n' > "$tmp/local-bin/php"
chmod +x "$tmp/local-bin/php"
printf 'APP_NAME=example\nREDIS_CLIENT=phpredis\n' > .env.example

local_php_suite() {
    local code
    : > "$tmp/php-calls"
    PHP_CALLS="$tmp/php-calls" TMPDIR="$tmp" PATH="$tmp/local-bin:$PATH" bash scripts/ci-local.sh --only='php suite' > "$tmp/local.out" 2>&1
    code=$?
    printf '%s %s' "$code" "$(paste -sd' ' "$tmp/php-calls")"
}

suite_ran='0 artisan test --parallel'
for env in 'REDIS_CLIENT=predis' 'export REDIS_CLIENT = "predis" # old' "REDIS_CLIENT=phpredis\nREDIS_CLIENT='predis'" 'REDIS_CLIENT='; do
    printf "REDIS_PASSWORD=quiet-word\n$env\n" > .env
    check "the local PHP suite does not start with $env" '1 ' "$(local_php_suite)"
    check "the refusal names the key and the value for $env" 1 "$(grep -c 'REDIS_CLIENT must be phpredis, as in .env.example' "$tmp/local.out")"
    check "the refusal prints nothing else of .env for $env" 0 "$(grep -cE 'quiet-word|predis( |$)' "$tmp/local.out")"
done
for env in 'REDIS_CLIENT=phpredis' 'REDIS_CLIENT="phpredis"\r' 'REDIS_CLIENT=phpredis # the extension' '#REDIS_CLIENT=predis' 'OLD_REDIS_CLIENT=predis'; do
    printf "$env\n" > .env
    check "the local PHP suite starts with $env" "$suite_ran" "$(local_php_suite)"
done
cp .env.example .env
check 'the local PHP suite starts with a copy of .env.example' "$suite_ran" "$(local_php_suite)"
rm .env
check 'the local PHP suite starts without .env' "$suite_ran" "$(local_php_suite)"

# --- the workflow ----------------------------------------------------------------

cd "$tree" || exit 1
workflow_faults="$(python3 - <<'PY'
import re
faults = []
bodies = {path: open(path, encoding="utf-8").read() for path in (".github/workflows/ci.yml", ".github/workflows/nightly.yml")}
for path, body in bodies.items():
    inside = None
    for number, line in enumerate(body.splitlines(), 1):
        depth = len(line) - len(line.lstrip())
        if inside is not None and line.strip() and depth <= inside:
            inside = None
        if re.match(r"\s*(- )?run: ", line):
            inside = depth
        if inside is not None and re.search(r"\$\{\{\s*(github|needs|inputs)\.", line):
            faults.append(f"{path}:{number} has an expression inside a script")
jobs = {}
for part in re.split(r"\n(?=  [a-z-]+:\n)", bodies[".github/workflows/ci.yml"].split("\njobs:", 1)[1]):
    found = re.match(r"\s*([a-z-]+):\n", part)
    if found:
        jobs[found.group(1)] = part
def condition(job):
    found = re.search(r"^    if: (.*)$", jobs.get(job, ""), re.M)
    return found.group(1) if found else None
runs_after_scope = "${{ !cancelled() && needs.scope.result == 'success' }}"
wanted = {"proved-base": "github.event_name != 'pull_request'", "scope": "${{ !cancelled() }}", "browser": "always()", "tests": "always()",
    **dict.fromkeys(("deploy-artefacts", "checks", "browser-shard", "tests-shard"), runs_after_scope)}
for job, expected in wanted.items():
    if condition(job) != expected:
        faults.append(f"{job} runs if: {condition(job)}")
for job, body in jobs.items():
    if job != "proved-base" and re.search(r"(checks|pull-requests|statuses): |secrets\.", body):
        faults.append(f"{job} reads more than the code")
# What starts a suite, what makes a red shard red, and what a run is compared with.
def step(name, condition, *lines):
    return "\n".join([f"      - name: {name}", f"        if: {condition}", *lines]) + "\n"
def aggregate(shards):
    return f"""    needs: [scope, {shards}]
    if: always()
    runs-on: ubuntu-latest
    timeout-minutes: 5
    permissions:
      contents: read

    steps:
      - name: Require every shard and the scope job to succeed
        env:
          SHARDS: ${{{{ needs.{shards}.result }}}}
          SCOPE: ${{{{ needs.scope.result }}}}
        run: |
          [ "$SHARDS" = success ] || {{ echo "{shards} concluded: $SHARDS"; exit 1; }}
          [ "$SCOPE" = success ] || {{ echo "scope concluded: $SCOPE"; exit 1; }}
"""
exact = {
    "tests-shard": [step("Run tests", "needs.scope.outputs.skip_php != 'true'",
        "        run: vendor/bin/pest --parallel --shard=${{ matrix.shard }}/3")],
    "browser-shard": [
        "      matrix: ${{ fromJSON(needs.scope.outputs.browser_matrix) }}\n",
        step("Run the chosen browser specs", "needs.scope.outputs.skip_browser != 'true' && matrix.project",
            "        env:", "          PROJECT: ${{ matrix.project }}", "          SPECS: ${{ matrix.specs }}", "        run: |",
            '          read -ra specs <<< "$SPECS"', '          bash scripts/ci-browser-specs.sh "$PROJECT" "${specs[@]}"'),
        step("Run browser tests", "needs.scope.outputs.skip_browser != 'true' && !matrix.project",
            "        env:", "          SHARD: ${{ matrix.shard }}",
            '        run: npm run test:browser -- --project=chromium --shard="$SHARD/18"')],
    "browser": [aggregate("browser-shard")],
    "tests": [aggregate("tests-shard")],
    "scope": [
        "    name: ${{ github.event_name != 'pull_request' && 'scope' || github.base_ref == 'main' && 'scope (pull request)' || 'scope (another branch)' }}\n",
        "          TESTED_TREE: ${{ needs.proved-base.outputs.tested_tree }}\n",
        "          BASE: ${{ github.event_name == 'pull_request' && (github.base_ref == 'main' && github.event.pull_request.base.sha || '') || needs.proved-base.outputs.base }}\n"],
}
for job, texts in exact.items():
    for text in texts:
        # A step or a job must end where its text ends, or a line after it could undo it.
        ending = "\n" if text.startswith("      - ") or "    steps:" in text else ""
        if text + ending not in jobs.get(job, "").rstrip() + "\n\n":
            faults.append(f"{job} no longer holds: {text.strip().splitlines()[0]}")
print("\n".join(faults))
PY
)" || workflow_faults="${workflow_faults:-the workflow check did not run}"
check 'the workflow keeps the names, the permissions and the scripts safe' '' "$workflow_faults"

if [ "$failures" -eq 0 ]; then
    printf 'ci-scope: all cases passed\n'
    exit 0
fi

printf 'ci-scope: %d case(s) failed\n' "$failures"
exit 1
