<?php

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Maths\MathsContent;
use App\Services\Maths\MathsGameButton;
use App\Support\Localization;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->root = sys_get_temp_dir().'/maths-section-'.bin2hex(random_bytes(6));
    File::makeDirectory($this->root.'/uz/topics', 0755, true);
    config()->set('edugames.maths.content_path', $this->root.'/uz');
    config()->set('edugames.seo.index', true);
    config()->set('app.public_url', 'https://edugames.uz');
    mathsLessons($this->root, ['birinchi' => true, 'qoralama' => false]);
});

afterEach(function (): void {
    File::deleteDirectory($this->root);
});

function mathsLessons(string $root, array $topics): void
{
    $template = json_decode((string) file_get_contents(resource_path('data/maths/uz/topics/qoldiqli-bolish.json')), true);

    foreach ($topics as $slug => $published) {
        file_put_contents($root.'/uz/topics/'.$slug.'.json', json_encode(array_replace($template, [
            'slug' => $slug,
            'published' => $published,
            'title' => 'Sinov mavzusi '.$slug,
            'heading' => 'Sarlavha '.$slug,
        ]), JSON_UNESCAPED_UNICODE));
    }

    file_put_contents($root.'/uz/index.json', json_encode(['topics' => array_keys($topics)]));
    app()->forgetScopedInstances();
}

function mathsAdmin(): User
{
    test()->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->givePermissionTo(config('admin.permissions.content_manage'));

    return $user;
}

function mathsOfficialSet(array $overrides = [], array $grades = [3], string $subject = 'matematika'): ContentSet
{
    $owner = User::query()->find((int) config('edugames.official_sets.owner_id'))
        ?? User::factory()->create(['id' => (int) config('edugames.official_sets.owner_id')]);
    $gradeIds = array_map(fn (int $number): int => (int) EducationGrade::query()->firstOrCreate(
        ['number' => $number],
        ['code' => 'g'.$number, 'name' => $number.'-sinf'],
    )->getKey(), $grades);
    $subjectId = EducationSubject::query()->updateOrCreate(
        ['slug' => $subject],
        ['code' => $subject, 'name' => $subject],
    )->getKey();

    return ContentSet::query()->create(array_replace([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'subject_id' => $subjectId,
        'type' => GameContentService::SET_TYPE,
        'title' => 'Official set',
        'slug' => 'official-'.Str::lower(Str::random(8)),
        'language' => 'uz',
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'items_count' => 30,
        'config' => [
            'game_key' => GameContentService::GAME_TUG_OF_WAR,
            'official_source' => 'math-uz-g3-remainder',
            'grade_ids' => $gradeIds,
        ],
    ], $overrides));
}

function mathsButton(): array
{
    return app(MathsGameButton::class)->resolve([
        'source' => 'math-uz-g3-remainder',
        'questions' => 30,
        'label' => 'Qoldiqli bo\'lish: 30 ta savol',
    ], 3);
}

it('shows a published topic with its own head', function (): void {
    $html = (string) $this->get('https://edugames.uz/uz/matematika/birinchi')->assertOk()->getContent();
    $template = app(MathsContent::class)->topic('birinchi');

    expect(substr_count($html, '<h1'))->toBe(1)
        ->and($html)->toContain('<title>Sinov mavzusi birinchi - EduGames.uz</title>')
        ->toContain('<meta name="description" content="'.e($template['description']).'">')
        ->toContain('<link rel="canonical" href="https://edugames.uz/uz/matematika/birinchi">')
        ->not->toContain('noindex')
        ->not->toContain(e(__('maths.draft')));

    preg_match_all('/<link rel="alternate" hreflang="([^"]+)" href="([^"]+)">/', $html, $alternates);

    expect(array_values(array_unique($alternates[1])))->toBe(['uz', 'x-default'])
        ->and(array_values(array_unique($alternates[2])))->toBe(['https://edugames.uz/uz/matematika/birinchi']);
});

it('answers 404 in every other language and for an unknown slug', function (): void {
    foreach (['en', 'ru', 'de', 'es'] as $locale) {
        $this->get('/'.$locale.'/matematika/birinchi')->assertNotFound();
    }

    $this->get('/uz/matematika/yoq-mavzu')->assertNotFound();
});

it('keeps a draft from everyone but a content administrator', function (): void {
    $this->get('/uz/matematika/qoralama')->assertNotFound();

    $this->actingAs(User::factory()->create(['email_verified_at' => now()]))
        ->get('/uz/matematika/qoralama')
        ->assertNotFound();

    $this->actingAs(mathsAdmin())
        ->get('/uz/matematika/qoralama')
        ->assertOk()
        ->assertSee('<meta name="robots" content="noindex, nofollow">', false)
        ->assertSee(__('maths.draft'));
});

it('sends the address without a language to the Uzbek page', function (): void {
    $this->get('/matematika/birinchi?a=1', ['Accept-Language' => 'en'])
        ->assertStatus(301)
        ->assertRedirect('/uz/matematika/birinchi?a=1');

    $this->get('/matematika/qoralama')->assertNotFound();
    $this->get('/matematika/yoq-mavzu')->assertNotFound();
});

it('leads every language of the header menu to a page that answers', function (): void {
    $html = (string) $this->get('/uz/matematika/birinchi')->assertOk()->getContent();

    preg_match_all('/href="([^"]+)"\s+x-bind:href="localeHref/', $html, $links);
    $paths = array_values(array_unique(array_map(fn (string $link): string => (string) parse_url($link, PHP_URL_PATH), $links[1])));

    expect($paths)->toEqualCanonicalizing([
        '/uz/matematika/birinchi',
        ...array_map(fn (string $locale): string => '/'.$locale.'/games/tug-of-war/math', array_values(array_diff(Localization::enabledLocales(), ['uz']))),
    ]);

    foreach ($paths as $path) {
        $this->get($path)->assertOk();
    }
});

it('lists a published topic once and never a draft, at once after publishing', function (): void {
    $first = (string) $this->get('/sitemap.xml')->assertOk()->getContent();

    expect(substr_count($first, '/matematika/birinchi'))->toBe(1)
        ->and($first)->toContain('<url><loc>https://edugames.uz/uz/matematika/birinchi</loc><lastmod>2026-12-27T00:00:00')
        ->not->toContain('/matematika/qoralama');

    mathsLessons($this->root, ['birinchi' => true, 'qoralama' => true]);

    $second = (string) $this->get('/sitemap.xml')->assertOk()->getContent();

    expect(substr_count($second, '/matematika/qoralama'))->toBe(1);
});

it('has no sitemap version while nothing is published', function (): void {
    expect(app(MathsContent::class)->version())->toHaveLength(12);

    mathsLessons($this->root, ['birinchi' => false, 'qoralama' => false]);

    expect(app(MathsContent::class)->version())->toBe('');
});

it('shares one reader per request and refuses a slug outside the index', function (): void {
    expect(app(MathsContent::class))->toBe(app(MathsContent::class))
        ->and(app(MathsContent::class)->topic('../index'))->toBeNull();
});

it('walks to published neighbours unless drafts are asked for', function (): void {
    mathsLessons($this->root, ['birinchi' => true, 'qoralama' => false, 'uchinchi' => true]);
    $content = app(MathsContent::class);
    $first = $content->topic('birinchi');

    expect($content->neighbours($first, false)['next']['slug'])->toBe('uchinchi')
        ->and($content->neighbours($first, true)['next']['slug'])->toBe('qoralama')
        ->and($content->neighbours($first, false)['previous'])->toBeNull();
});

it('gives a picture only when the manifest has it', function (): void {
    expect(app(MathsContent::class)->pictures())->toBe([]);

    file_put_contents($this->root.'/pictures.json', json_encode(['remainder-groups-v1.webp' => ['width' => 1200, 'height' => 620]]));
    app()->forgetScopedInstances();

    $response = $this->get('https://edugames.uz/uz/matematika/birinchi')->assertOk();

    expect(array_keys($response->viewData('pictures')))->toBe(['remainder-groups-v1.webp'])
        ->and($response->viewData('seo')['image'])->toBe('https://edugames.uz/images/maths/remainder-groups-v1.webp');
});

it('describes the page in json-ld that parses', function (): void {
    $html = (string) $this->get('https://edugames.uz/uz/matematika/birinchi')->assertOk()->getContent();

    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $blocks);

    expect(substr_count($html, '<h1'))->toBe(1)
        ->and($blocks[1])->toHaveCount(1);
    $items = collect($blocks[1])->map(fn (string $json): array => json_decode(trim($json), true, flags: JSON_THROW_ON_ERROR))->keyBy('@type');

    expect($items['Article']['inLanguage'])->toBe('uz')
        ->and($items['Article']['mainEntityOfPage'])->toBe('https://edugames.uz/uz/matematika/birinchi')
        ->and($items['Article']['author']['name'])->toBe('EduGames.uz')
        ->and($items->keys()->all())->toBe(['Article']);
});

it('links the official set that matches the game exactly', function (): void {
    $set = mathsOfficialSet();

    expect(mathsButton())->toBe([
        'url' => route('games.tug-of-war.play', ['locale' => 'uz', 'contentSet' => $set]),
        'label' => 'Qoldiqli bo\'lish: 30 ta savol',
    ]);
});

it('falls back to the general game when the set does not match', function (Closure $arrange): void {
    $arrange();

    expect(mathsButton())->toBe([
        'url' => route('games.tug-of-war.demo.play', ['locale' => 'uz', 'slug' => 'math']),
        'label' => __('maths.game.general'),
    ]);
})->with([
    'missing set' => [fn () => null],
    'private set' => [fn () => mathsOfficialSet(['visibility' => 'private'])],
    'wrong grade' => [fn () => mathsOfficialSet(grades: [4])],
    'two grades' => [fn () => mathsOfficialSet(grades: [3, 4])],
    'wrong count' => [fn () => mathsOfficialSet(['items_count' => 29])],
    'wrong subject' => [fn () => mathsOfficialSet(subject: 'ona-tili')],
    'banned owner' => [function (): void {
        mathsOfficialSet()->owner->forceFill(['is_ban' => true])->save();
    }],
    'two sets with one source' => [function (): void {
        mathsOfficialSet();
        mathsOfficialSet();
    }],
]);

it('writes one log line for two views of a page without its set', function (): void {
    Log::spy();

    $this->get('/uz/matematika/birinchi')->assertOk();
    app()->forgetScopedInstances();
    $this->get('/uz/matematika/birinchi')->assertOk();

    Log::shouldHaveReceived('warning')
        ->with('maths.game_set_unavailable', ['source' => 'math-uz-g3-remainder', 'grade' => 3])
        ->once();
});

it('keeps the other sitemap entries when a lesson date is impossible', function (): void {
    mathsLessons($this->root, ['birinchi' => true, 'qoralama' => true]);
    $file = $this->root.'/uz/topics/qoralama.json';
    $lesson = json_decode((string) file_get_contents($file), true);
    $lesson['updated_at'] = '2026-13-45';
    file_put_contents($file, json_encode($lesson, JSON_UNESCAPED_UNICODE));
    app()->forgetScopedInstances();

    $xml = (string) $this->get('/sitemap.xml')->assertOk()->getContent();

    expect($xml)->toContain('<url><loc>https://edugames.uz/uz/matematika/birinchi</loc><lastmod>2026-12-27T00:00:00')
        ->toContain('<url><loc>https://edugames.uz/uz/matematika/qoralama</loc></url>')
        ->toContain('<loc>https://edugames.uz/uz/about</loc>');
});

it('tells which exercise every answer button opens', function (): void {
    $html = (string) $this->get('/uz/matematika/birinchi')->assertOk()->getContent();

    preg_match_all('#<summary><span>'.preg_quote(e(__('maths.show_answer')), '#').'<span class="sr-only">: ([^<]+)</span></span>#', $html, $names);

    expect($names[1])->toHaveCount(substr_count($html, '<summary><span>'.e(__('maths.show_answer'))))
        ->toHaveCount(10)
        ->and(array_unique($names[1]))->toHaveCount(10)
        ->and($names[1])->toContain(e(__('maths.own')), e(__('maths.answer_of', ['section' => __('maths.exercises'), 'number' => 1])));
});

it('gives every summary of a lesson its own name', function (string $slug): void {
    $template = json_decode((string) file_get_contents(resource_path('data/maths/uz/topics/'.$slug.'.json')), true);
    file_put_contents($this->root.'/uz/topics/birinchi.json', json_encode(array_replace($template, ['slug' => 'birinchi', 'published' => true]), JSON_UNESCAPED_UNICODE));
    app()->forgetScopedInstances();
    $html = (string) $this->get('/uz/matematika/birinchi')->assertOk()->getContent();

    preg_match_all('#<summary>(.*?)</summary>#s', Str::before(Str::after($html, '<div class="maths-page">'), '</article>'), $summaries);
    $names = array_map(fn (string $summary): string => trim(strip_tags($summary)), $summaries[1]);

    expect(count($names))->toBeGreaterThan(8)
        ->and($names)->toBe(array_values(array_unique($names)));
})->with(['qoldiqli-bolish', 'jadval-va-diagramma']);

it('names all five table buttons when the example has no table', function (): void {
    $template = json_decode((string) file_get_contents(resource_path('data/maths/uz/topics/jadval-va-diagramma.json')), true);
    unset($template['example']['table']);
    file_put_contents($this->root.'/uz/topics/birinchi.json', json_encode(array_replace($template, ['slug' => 'birinchi', 'published' => true]), JSON_UNESCAPED_UNICODE));
    app()->forgetScopedInstances();
    $html = (string) $this->get('/uz/matematika/birinchi')->assertOk()->getContent();

    preg_match_all('#<summary><span>'.preg_quote(e(__('maths.table_numbers')), '#').'<span class="sr-only">: ([^<]+)</span></span>#', $html, $names);

    expect($names[1])->toHaveCount(5)
        ->and(array_unique($names[1]))->toHaveCount(5);
});

it('shows a caption only under its picture', function (): void {
    $this->get('/uz/matematika/birinchi')->assertOk()->assertDontSee('<figcaption', false);

    File::copy(resource_path('data/maths/pictures.json'), $this->root.'/pictures.json');
    app()->forgetScopedInstances();

    $this->get('/uz/matematika/birinchi')->assertOk()->assertSee('<figcaption', false);
});

it('puts a decorative strip first in its part and none in a lesson without strips', function (): void {
    File::copy(resource_path('data/maths/pictures.json'), $this->root.'/pictures.json');
    app()->forgetScopedInstances();
    $html = (string) $this->get('/uz/matematika/birinchi')->assertOk()->getContent();

    preg_match_all('#<section id="([a-z-]+)"[^>]*>\s*(?:<div class="maths-scene maths-scene--(left|right)">\s*)?<img class="(?:maths-scene|maths-scene__img)" src="[^"]+/(scene-[a-z-]+-v1\.webp)" width="1200" height="540" alt="" loading="lazy" decoding="async">\s*<h2>([^<]+)</h2>#', $html, $found, PREG_SET_ORDER);

    expect(array_map(fn (array $strip): array => [$strip[1], $strip[2], $strip[3], $strip[4]], $found))->toBe([
        ['oxirgi-qadam', 'right', 'scene-teacher-v1.webp', e(__('maths.faded'))],
        ['ozingiz', 'left', 'scene-pair-v1.webp', e(__('maths.own'))],
        ['mashqlar', 'right', 'scene-thinking-v1.webp', e(__('maths.exercises'))],
        ['oyin', '', 'scene-tug-v1.webp', e(__('maths.play'))],
    ])->and(substr_count($html, 'images/maths/scene-'))->toBe(4);

    foreach (['namuna', 'oxirgi-qadam', 'ozingiz', 'xato', 'mashqlar', 'oyin', 'keyinroq', 'oqituvchi', 'ota-ona'] as $part) {
        expect(substr_count(Str::before(Str::after($html, '<section id="'.$part.'"'), '</section>'), '<h2'))->toBe(1);
    }

    $file = $this->root.'/uz/topics/birinchi.json';
    $lesson = json_decode((string) file_get_contents($file), true);
    unset($lesson['strips']);
    file_put_contents($file, json_encode($lesson, JSON_UNESCAPED_UNICODE));
    app()->forgetScopedInstances();

    $this->get('/uz/matematika/birinchi')->assertOk()->assertDontSee('maths-scene', false);
});

it('leaves out a strip whose file is not in the manifest', function (): void {
    file_put_contents($this->root.'/pictures.json', json_encode(['scene-pair-v1.webp' => ['width' => 1200, 'height' => 540]]));
    app()->forgetScopedInstances();
    $html = (string) $this->get('/uz/matematika/birinchi')->assertOk()->getContent();

    expect(substr_count($html, 'images/maths/scene-'))->toBe(1)
        ->and($html)->toContain('scene-pair-v1.webp')
        ->and(substr_count($html, 'class="maths-scene '))->toBe(1)
        ->and($html)->toContain('<h2>'.e(__('maths.faded')).'</h2>');
});

it('keeps a dash before a number with its neighbours', function (): void {
    $render = fn (string $value): string => Blade::render('<x-maths.text :value="$value" />', ['value' => $value]);
    $space = "\u{00A0}";

    expect($render("Bo'linma — 5."))->toBe("Bo&#039;linma{$space}—{$space}5.")
        ->and($render('uzum – `20`'))->toBe("uzum{$space}–{$space}<span class=\"maths-calc\">20</span>")
        ->and($render('guruhlar — nuqtalar 5 − 2'))->toBe('guruhlar — nuqtalar 5 − 2');
});

it('puts the numbers of the exercise chart after the exercises', function (): void {
    $template = json_decode((string) file_get_contents(resource_path('data/maths/uz/topics/jadval-va-diagramma.json')), true);
    file_put_contents($this->root.'/uz/topics/birinchi.json', json_encode(array_replace($template, ['slug' => 'birinchi', 'published' => true]), JSON_UNESCAPED_UNICODE));
    app()->forgetScopedInstances();
    $html = (string) $this->get('/uz/matematika/birinchi')->assertOk()->getContent();
    $exercises = Str::before(Str::after($html, '<section id="mashqlar"'), '</section>');

    expect(substr_count($exercises, e(__('maths.table_numbers'))))->toBeGreaterThan(0)
        ->and(strpos($exercises, e(__('maths.table_numbers'))))->toBeGreaterThan(strrpos($exercises, '</ol>'));
});

function mathsBoardSet(array $overrides = [], array $grades = [3, 4, 5]): ContentSet
{
    $set = mathsOfficialSet(array_replace(['items_count' => 20], $overrides), $grades);
    $set->forceFill(['config' => array_replace($set->config, [
        'game_key' => GameContentService::GAME_JEOPARDY,
        'official_source' => 'math-uz-picture-board-charts',
    ])])->save();

    return $set;
}

function mathsBoardButton(string $game = 'jeopardy'): array
{
    return app(MathsGameButton::class)->resolve([
        'game' => $game,
        'source' => 'math-uz-picture-board-charts',
        'questions' => 20,
        'label' => 'Diagramma va naqshlar: 20 ta savol',
    ], 4);
}

it('leads to the board for a jeopardy game of a set that holds the grade', function (): void {
    $set = mathsBoardSet();

    expect(mathsBoardButton())->toBe([
        'url' => route('games.jeopardy.play', ['locale' => 'uz', 'contentSet' => $set]),
        'label' => 'Diagramma va naqshlar: 20 ta savol',
    ]);
});

it('falls back to the general game when the board does not match', function (Closure $arrange, string $game): void {
    Log::spy();
    $arrange();

    expect(mathsBoardButton($game))->toBe([
        'url' => route('games.tug-of-war.demo.play', ['locale' => 'uz', 'slug' => 'math']),
        'label' => __('maths.game.general'),
    ]);

    Log::shouldHaveReceived('warning')
        ->with('maths.game_set_unavailable', ['source' => 'math-uz-picture-board-charts', 'grade' => 4])
        ->once();
})->with([
    'grade not held' => [fn () => mathsBoardSet(grades: [3, 5]), 'jeopardy'],
    'private board' => [fn () => mathsBoardSet(['visibility' => 'private']), 'jeopardy'],
    'another count' => [fn () => mathsBoardSet(['items_count' => 19]), 'jeopardy'],
    'unknown game' => [fn () => mathsBoardSet(), 'baraban'],
]);

it('shows the grade and no quarter for a lesson without one', function (): void {
    $file = $this->root.'/uz/topics/birinchi.json';
    $lesson = json_decode((string) file_get_contents($file), true);
    unset($lesson['quarter']);
    file_put_contents($file, json_encode($lesson, JSON_UNESCAPED_UNICODE));
    app()->forgetScopedInstances();

    $html = (string) $this->get('/uz/matematika/birinchi')->assertOk()->getContent();
    $kicker = Str::before(Str::after($html, '<p class="maths-kicker">'), '</p>');

    expect($kicker)->toContain(e(__('maths.grade', ['number' => 3], 'uz')))
        ->not->toContain('chorak')
        ->not->toContain('·');
});

it('links the published lessons from the Uzbek maths game page only', function (): void {
    $published = route('maths.topic', ['locale' => 'uz', 'slug' => 'birinchi']);
    $draft = route('maths.topic', ['locale' => 'uz', 'slug' => 'qoralama']);

    $this->get('/uz/games/tug-of-war/math')->assertOk()
        ->assertSee('href="'.$published.'"', false)
        ->assertSee('Sarlavha birinchi')
        ->assertSee(__('maths.lessons', [], 'uz'))
        ->assertSee('id="demoAboutLessonsTitle"', false)
        ->assertViewHas('demoAboutI18n', fn (array $texts): bool => $texts['ru']['demoAboutLessonsTitle'] === __('maths.lessons', [], 'ru'))
        ->assertDontSee('href="'.$draft.'"', false);

    $this->get('/uz/games/tug-of-war/chemistry')->assertOk()
        ->assertDontSee('/matematika/birinchi', false);

    $this->get('/en/games/tug-of-war/math')->assertOk()
        ->assertDontSee('/matematika/birinchi', false)
        ->assertDontSee('id="demoAboutLessonsTitle"', false);
});
