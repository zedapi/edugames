<?php

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\Lesson;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Maths\MathsContent;
use App\Services\Maths\MathsGameButton;
use App\Support\Localization;
use App\Support\PlayCount;
use Carbon\CarbonImmutable;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Blade;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;
use Tests\Support\ListedLesson;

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

function mathsLessons(string $root, array $topics, mixed $open = true): void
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

    file_put_contents($root.'/uz/index.json', json_encode(['published' => $open, 'topics' => array_keys($topics)]));
    app()->forgetScopedInstances();
}

/**
 * @param  array<string, mixed>  $values
 */
function mathsChange(string $root, string $slug, array $values): void
{
    $file = $root.'/uz/topics/'.$slug.'.json';
    file_put_contents($file, json_encode(array_replace(json_decode((string) file_get_contents($file), true), $values), JSON_UNESCAPED_UNICODE));
    app()->forgetScopedInstances();
}

function mathsAdmin(): User
{
    test()->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->givePermissionTo(config('admin.permissions.content_manage'));

    return $user;
}

function mathsViewer(string $who): ?User
{
    if ($who === 'editor') {
        return mathsAdmin();
    }

    if ($who === 'guest') {
        return null;
    }

    test()->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create(['email_verified_at' => now()]);

    if ($who === 'lesson editor') {
        Gate::define('manage-lessons', fn (User $candidate): bool => $candidate->is($user));
    }

    return $user;
}

/**
 * @return array<string, int|string|bool>
 */
function mathsReaders(?User $viewer): array
{
    $page = function (string $path) use ($viewer) {
        app()->forgetScopedInstances();

        return ($viewer === null ? test() : test()->actingAs($viewer))->get('https://edugames.uz'.$path);
    };
    $links = fn (string $path): string => (string) $page($path)->getContent();
    $public = 'https://edugames.uz/uz/matematika/birinchi"';
    $closed = 'https://edugames.uz/uz/matematika/qoralama"';
    $sitemap = $links('/sitemap.xml');

    return [
        'list' => $page('/uz/matematika')->status(),
        'topic' => $page('/uz/matematika/birinchi')->status(),
        'closed topic' => $page('/uz/matematika/qoralama')->status(),
        'closed neighbour on the topic' => str_contains($links('/uz/matematika/birinchi'), $closed),
        'bare list' => $page('/matematika')->status(),
        'bare topic' => $page('/matematika/birinchi')->status(),
        'bare closed topic' => $page('/matematika/qoralama')->status(),
        'lesson page' => str_contains($links('/uz/lessons/dars'), $public),
        'lesson page of the closed topic' => str_contains($links('/uz/lessons/yopiq-dars'), $closed),
        'game page' => str_contains($links('/uz/games/tug-of-war/math'), $public),
        'game page, closed topic' => str_contains($links('/uz/games/tug-of-war/math'), $closed),
        'sitemap list' => substr_count($sitemap, '<loc>https://edugames.uz/uz/matematika</loc>'),
        'sitemap topics' => substr_count($sitemap, '/uz/matematika/'),
    ];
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

it('shows the section to each viewer as the two flags say', function (string $who, bool $open): void {
    config()->set('edugames.lessons.enabled', true);
    ListedLesson::create('dars', ['article' => 'birinchi']);
    ListedLesson::create('yopiq-dars', ['article' => 'qoralama']);
    mathsLessons($this->root, ['birinchi' => true, 'qoralama' => false], $open);
    $public = $open ? 200 : 404;
    $editor = $who === 'editor';

    expect(mathsReaders(mathsViewer($who)))->toBe([
        'list' => $editor ? 200 : $public,
        'topic' => $editor ? 200 : $public,
        'closed topic' => $editor ? 200 : 404,
        'closed neighbour on the topic' => $editor && ! $open,
        'bare list' => $open ? 301 : 404,
        'bare topic' => $open ? 301 : 404,
        'bare closed topic' => 404,
        'lesson page' => $open,
        'lesson page of the closed topic' => false,
        'game page' => $open,
        'game page, closed topic' => false,
        'sitemap list' => $open ? 1 : 0,
        'sitemap topics' => $open ? 1 : 0,
    ]);
})->with(['guest', 'user', 'lesson editor', 'editor'])->with(['closed list' => [false], 'open list' => [true]]);

it('counts every value of the list flag but true as closed', function (mixed $flag): void {
    mathsLessons($this->root, ['birinchi' => true], $flag);

    $this->get('/uz/matematika/birinchi')->assertNotFound();
    $this->get('/uz/matematika')->assertNotFound();
    expect(app(MathsContent::class)->published())->toBe([])
        ->and(app(MathsContent::class)->version())->toBe('');
})->with(['text' => 'true', 'number' => 1, 'null' => null, 'list' => [[true]]]);

it('is closed while the index misses the flag, cannot be read or names no public topic', function (string $index): void {
    file_put_contents($this->root.'/uz/index.json', $index);
    app()->forgetScopedInstances();

    $this->get('/uz/matematika/birinchi')->assertNotFound();
    $this->get('/uz/matematika')->assertNotFound();
    $this->get('/matematika')->assertNotFound();
})->with([
    'no flag' => '{"topics":["birinchi"]}',
    'broken' => '{"published":true,"topics":["birinchi"',
    'only a closed topic' => '{"published":true,"topics":["qoralama"]}',
]);

it('takes the rows out of a cached sitemap at once after the list is closed', function (): void {
    expect(substr_count((string) $this->get('/sitemap.xml')->getContent(), '/uz/matematika'))->toBe(2);

    mathsLessons($this->root, ['birinchi' => true, 'qoralama' => false], false);

    expect((string) $this->get('/sitemap.xml')->getContent())->not->toContain('/uz/matematika');
});

it('dates the list in the sitemap by its latest public topic', function (): void {
    mathsLessons($this->root, ['birinchi' => true, 'ikkinchi' => true, 'qoralama' => false]);
    mathsChange($this->root, 'ikkinchi', ['updated_at' => '2027-01-05']);
    mathsChange($this->root, 'qoralama', ['updated_at' => '2027-02-05']);

    expect((string) $this->get('/sitemap.xml')->getContent())
        ->toContain('<url><loc>https://edugames.uz/uz/matematika</loc><lastmod>2027-01-05T00:00:00');
});

it('answers the address of the list in one language only', function (): void {
    $this->get('/matematika?grade=3', ['Accept-Language' => 'en'])
        ->assertStatus(301)
        ->assertRedirect('/uz/matematika?grade=3');

    foreach (['en', 'ru', 'de', 'es'] as $locale) {
        $this->get('/'.$locale.'/matematika')->assertNotFound();
    }

    $this->get('/uz/matematika/3-sinf')->assertNotFound();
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

    preg_match_all('#<summary[^>]*>\s*<span>'.preg_quote(e(__('maths.show_answer')), '#').'<span class="sr-only">: ([^<]+)</span></span>#', $html, $names);

    expect($names[1])->toHaveCount(preg_match_all('#<summary[^>]*>\s*<span>'.preg_quote(e(__('maths.show_answer')), '#').'#', $html))
        ->toHaveCount(10)
        ->and(array_unique($names[1]))->toHaveCount(10)
        ->and($names[1])->toContain(e(__('maths.own')), e(__('maths.answer_of', ['section' => __('maths.exercises'), 'number' => 1])));
});

it('gives every summary of a lesson its own name', function (string $slug): void {
    $template = json_decode((string) file_get_contents(resource_path('data/maths/uz/topics/'.$slug.'.json')), true);
    file_put_contents($this->root.'/uz/topics/birinchi.json', json_encode(array_replace($template, ['slug' => 'birinchi', 'published' => true]), JSON_UNESCAPED_UNICODE));
    app()->forgetScopedInstances();
    $html = (string) $this->get('/uz/matematika/birinchi')->assertOk()->getContent();

    preg_match_all('#<summary[^>]*>(.*?)</summary>#s', Str::after($html, '<div class="dashboard-page maths-page">'), $summaries);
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

    preg_match_all('#<summary[^>]*>\s*<span>'.preg_quote(e(__('maths.table_numbers')), '#').'<span class="sr-only">: ([^<]+)</span></span>#', $html, $names);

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

    $parts = ['namuna', 'oxirgi-qadam', 'ozingiz', 'xato', 'mashqlar', 'oyin', 'keyinroq', 'oqituvchi', 'ota-ona'];
    $part = fn (string $id): string => Str::before(Str::after($html, 'id="'.$id.'"'), '</section>');
    $strips = [];

    foreach ($parts as $id) {
        if (preg_match('#<img class="maths-strip( maths-strip--(left|right))?" src="[^"]+/(scene-[a-z-]+-v\d\.webp)" width="1200" height="(540|675)" alt="" loading="lazy" decoding="async">#', $part($id), $strip) === 1) {
            $strips[$id] = [$strip[2], $strip[3], (int) $strip[4]];
            expect(strpos($part($id), '</h2>'))->toBeLessThan(strpos($part($id), '<img'));
        }
    }

    expect($strips)->toBe([
        'oxirgi-qadam' => ['right', 'scene-teacher-v2.webp', 675],
        'ozingiz' => ['left', 'scene-pair-v1.webp', 540],
        'mashqlar' => ['right', 'scene-thinking-v1.webp', 540],
        'oyin' => ['', 'scene-tug-v1.webp', 540],
    ])->and(substr_count($html, 'images/maths/scene-'))->toBe(4);

    foreach ($parts as $id) {
        expect(substr_count($part($id), '<h2'))->toBe(1);
    }

    $file = $this->root.'/uz/topics/birinchi.json';
    $lesson = json_decode((string) file_get_contents($file), true);
    unset($lesson['strips']);
    file_put_contents($file, json_encode($lesson, JSON_UNESCAPED_UNICODE));
    app()->forgetScopedInstances();

    $this->get('/uz/matematika/birinchi')->assertOk()->assertDontSee('maths-strip', false);
});

it('leaves out a strip whose file is not in the manifest', function (): void {
    file_put_contents($this->root.'/pictures.json', json_encode(['scene-pair-v1.webp' => ['width' => 1200, 'height' => 540]]));
    app()->forgetScopedInstances();
    $html = (string) $this->get('/uz/matematika/birinchi')->assertOk()->getContent();

    expect(substr_count($html, 'images/maths/scene-'))->toBe(1)
        ->and($html)->toContain('scene-pair-v1.webp')
        ->and(substr_count($html, 'class="maths-strip'))->toBe(1)
        ->and($html)->toContain('>'.e(__('maths.faded')).'</h2>');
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
    $exercises = Str::before(Str::after($html, 'id="mashqlar"'), '</section>');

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

/**
 * @return list<string>
 */
function mathsChips(string $markup): array
{
    preg_match_all('#<span data-chip[^>]*>(.*?)</span>#s', $markup, $chips);

    return array_map(fn (string $chip): string => trim(html_entity_decode(strip_tags($chip), ENT_QUOTES)), $chips[1]);
}

/**
 * @return list<string>
 */
function mathsListed(string $html): array
{
    preg_match_all('/data-maths-card="([^"]+)"/', $html, $cards);

    return $cards[1];
}

it('shows the grade and no quarter for a lesson without one', function (): void {
    mathsChange($this->root, 'birinchi', ['quarter' => null]);

    expect(mathsChips((string) $this->get('/uz/matematika/birinchi')->assertOk()->getContent()))->toBe(['3-sinf', 'Matematika']);
});

it('shows the questions and all plays of the first game, those of earlier days too', function (): void {
    mathsOfficialSet(['plays_count' => 1235]);
    $chips = ['30 ta savol', PlayCount::label(1235), '3-sinf', 'Matematika', '2-chorak'];

    foreach (['/uz/matematika/birinchi', '/uz/matematika'] as $path) {
        $html = (string) $this->get($path)->assertOk()->getContent();

        expect(mathsChips($html))->toBe($chips)
            ->and($html)->toContain(e(__('games.play')));
    }
});

it('adds the plays of today that only the counters of each game hold', function (): void {
    mathsLessons($this->root, ['birinchi' => true, 'ikkinchi' => true]);
    mathsChange($this->root, 'ikkinchi', ['grades' => [4], 'games' => [[
        'game' => 'jeopardy', 'source' => 'math-uz-picture-board-charts', 'questions' => 20, 'label' => 'Sinov',
    ]]]);
    $rope = mathsOfficialSet(['plays_count' => 40])->getKey();
    $board = mathsBoardSet(['plays_count' => 7])->getKey();
    $today = ["content_set|tug_of_war|{$rope}|{$rope}" => '3', "content_set|jeopardy|{$board}|{$board}" => '5'];
    Redis::shouldReceive('hMget')->andReturnUsing(fn (string $key, array $fields): array => array_map(fn (string $field): string => str_ends_with($key, CarbonImmutable::today()->format('Ymd')) ? $today[$field] ?? '0' : '0', $fields));
    $plays = fn (string $path): array => array_values(array_filter(
        mathsChips((string) $this->get($path)->assertOk()->getContent()),
        fn (string $chip): bool => in_array($chip, array_map(PlayCount::label(...), [7, 12, 40, 43]), true),
    ));

    expect($plays('/uz/matematika'))->toBe([PlayCount::label(43), PlayCount::label(12)])
        ->and($plays('/uz/matematika/birinchi'))->toBe([PlayCount::label(43), PlayCount::label(12)])
        ->and($plays('/uz/matematika/ikkinchi'))->toBe([PlayCount::label(12), PlayCount::label(43)]);
});

it('puts the games of the topic alone in the game part, none of a neighbour', function (): void {
    mathsLessons($this->root, ['birinchi' => true, 'ikkinchi' => true, 'uchinchi' => true]);
    $game = fn (string $source): array => ['source' => $source, 'questions' => 30, 'label' => 'Tugma '.$source];
    $urls = [];

    foreach (['oldingi', 'asosiy', 'keyingi'] as $source) {
        $set = mathsOfficialSet();
        $set->forceFill(['config' => array_replace($set->config, ['official_source' => $source])])->save();
        $urls[$source] = route('games.tug-of-war.play', ['locale' => 'uz', 'contentSet' => $set]);
    }

    $board = mathsBoardSet();
    mathsChange($this->root, 'birinchi', ['games' => [$game('oldingi')]]);
    mathsChange($this->root, 'ikkinchi', ['games' => [$game('asosiy'), [
        ...$game('math-uz-picture-board-charts'), 'game' => 'jeopardy', 'questions' => 20,
    ]]]);
    mathsChange($this->root, 'uchinchi', ['games' => [$game('keyingi')]]);

    $part = Str::before(Str::after((string) $this->get('/uz/matematika/ikkinchi')->assertOk()->getContent(), 'id="oyin"'), '</section>');
    preg_match_all('#<a href="([^"]+)"[^>]*>(.*?)</a>#s', $part, $links, PREG_SET_ORDER);

    expect(array_map(fn (array $link): array => [$link[1], trim(strip_tags($link[2]))], $links))->toBe([
        [$urls['asosiy'], 'Tugma asosiy'],
        [route('games.jeopardy.play', ['locale' => 'uz', 'contentSet' => $board]), 'Tugma math-uz-picture-board-charts'],
    ]);
});

it('marks a closed list and its public topic as a draft for an editor and for search engines', function (string $path): void {
    mathsLessons($this->root, ['birinchi' => true], false);
    $html = (string) $this->actingAs(mathsAdmin())->get($path)->assertOk()->getContent();
    $head = Str::before(Str::after($html, '<div class="dashboard-surface-header'), '<div class="dashboard-surface-body');
    preg_match_all('#<span data-maths-draft[^>]*>(.*?)</span>#s', $head, $chips);

    expect($html)->toContain('<meta name="robots" content="noindex, nofollow">')
        ->and(array_map(fn (string $chip): string => trim(strip_tags($chip)), $chips[1]))->toBe(['Qoralama']);
})->with(['the list' => ['/uz/matematika'], 'a topic' => ['/uz/matematika/birinchi']]);

it('names the general game on every button and shows no number when the set is missing', function (): void {
    $general = route('games.tug-of-war.demo.play', ['locale' => 'uz', 'slug' => 'math']);

    foreach (['/uz/matematika/birinchi' => 2, '/uz/matematika' => 1] as $path => $buttons) {
        $page = Str::after((string) $this->get($path)->assertOk()->getContent(), '<section class="dashboard-surface');

        expect(mathsChips($page))->toBe(['3-sinf', 'Matematika', '2-chorak'])
            ->and(preg_match_all('#<a\s+href="'.preg_quote($general, '#').'"[^>]*>(.*?)</a>#s', $page, $links))->toBe($buttons)
            ->and(array_unique(array_map(fn (string $link): string => trim(html_entity_decode(strip_tags($link), ENT_QUOTES)), $links[1])))->toBe([__('maths.game.general')]);
    }
});

it('orders the list by plays, then by date, then as the file, and puts a topic without its set last', function (): void {
    $game = fn (string $source): array => ['games' => [['source' => $source, 'questions' => 30, 'label' => 'Sinov']]];
    $topics = ['toplamsiz', 'oynalmagan', 'kam', 'teng-eski', 'teng-yangi', 'teng-yangi-ikki', 'kop'];
    mathsLessons($this->root, array_fill_keys($topics, true));

    foreach (['oynalmagan' => 0, 'kam' => 1, 'teng-eski' => 5, 'teng-yangi' => 5, 'teng-yangi-ikki' => 5, 'kop' => 9] as $slug => $plays) {
        $set = mathsOfficialSet(['plays_count' => $plays]);
        $set->forceFill(['config' => array_replace($set->config, ['official_source' => $slug])])->save();
        mathsChange($this->root, $slug, $game($slug));
    }

    mathsChange($this->root, 'toplamsiz', [...$game('yoq'), 'updated_at' => '2027-03-01']);
    mathsChange($this->root, 'teng-yangi', ['updated_at' => '2027-01-02']);
    mathsChange($this->root, 'teng-yangi-ikki', ['updated_at' => '2027-01-02']);

    expect(mathsListed((string) $this->get('/uz/matematika')->assertOk()->getContent()))
        ->toBe(['kop', 'teng-yangi', 'teng-yangi-ikki', 'teng-eski', 'kam', 'oynalmagan', 'toplamsiz']);
});

it('asks the database the same number of times for two topics and for fourteen', function (): void {
    $count = function (int $number): int {
        $slugs = array_map(fn (int $place): string => 'mavzu-'.$number.'-'.$place, range(1, $number));
        mathsLessons($this->root, array_fill_keys($slugs, true));

        foreach ($slugs as $place => $slug) {
            $set = $place % 2 === 0 ? mathsOfficialSet() : mathsBoardSet(['items_count' => 30]);
            $set->forceFill(['config' => array_replace($set->config, ['official_source' => $slug])])->save();
            mathsChange($this->root, $slug, ['games' => [['game' => $set->config['game_key'], 'source' => $slug, 'questions' => 30, 'label' => 'Sinov']]]);
        }

        $this->get('/uz/matematika')->assertOk();
        app()->forgetScopedInstances();
        DB::flushQueryLog();
        DB::enableQueryLog();
        $html = (string) $this->get('/uz/matematika')->assertOk()->getContent();
        DB::disableQueryLog();

        expect(mathsListed($html))->toHaveCount($number)
            ->and($html)->not->toContain(e(__('maths.game.general')));

        return count(DB::getQueryLog());
    };

    expect($count(2))->toBeGreaterThan(3)->toBe($count(14));
});

it('describes the list to a search engine and keeps a chosen grade out of it', function (): void {
    $view = fn (string $query = ''): array => $this->get('https://edugames.uz/uz/matematika'.$query)->assertOk()->viewData('seo');

    expect($view())->toBe([
        'title' => __('maths.seo_title').' - EduGames.uz',
        'description' => __('maths.description'),
        'canonical' => 'https://edugames.uz/uz/matematika',
    ])->and($view('?grade=3'))->toMatchArray(['canonical' => 'https://edugames.uz/uz/matematika', 'robots' => 'noindex, follow']);

    $this->get('https://edugames.uz/uz/matematika?grade=3')
        ->assertSee('<link rel="canonical" href="https://edugames.uz/uz/matematika">', false)
        ->assertSee('noindex, follow', false);
    $this->get('https://edugames.uz/uz/matematika')->assertDontSee('noindex', false)->assertDontSee('application/ld+json', false);
});

it('takes a whole grade from 1 to 5 as a filter and nothing else', function (string $query, array $shown, string $chosen): void {
    mathsLessons($this->root, ['birinchi' => true, 'ikkinchi' => true]);
    mathsChange($this->root, 'ikkinchi', ['grades' => [4]]);

    $response = $this->get('/uz/matematika?'.$query)->assertOk();

    expect(mathsListed((string) $response->getContent()))->toBe($shown)
        ->and($response->viewData('selectedGradeId'))->toBe($chosen);
})->with([
    'a grade' => ['grade=3', ['birinchi'], '3'],
    'a grade without topics' => ['grade=5', [], '5'],
    'a list' => ['grade[]=3', ['birinchi', 'ikkinchi'], ''],
    'a leading zero' => ['grade=03', ['birinchi', 'ikkinchi'], ''],
    'too high' => ['grade=6', ['birinchi', 'ikkinchi'], ''],
    'zero' => ['grade=0', ['birinchi', 'ikkinchi'], ''],
    'a word' => ['grade=3a', ['birinchi', 'ikkinchi'], ''],
    'nothing' => ['grade=', ['birinchi', 'ikkinchi'], ''],
]);

it('offers the grades this viewer sees and the chosen one', function (): void {
    mathsLessons($this->root, ['birinchi' => true, 'qoralama' => false]);
    mathsChange($this->root, 'qoralama', ['grades' => [4]]);
    $grades = fn (string $query = ''): array => array_column($this->get('/uz/matematika'.$query)->assertOk()->viewData('gradeOptions'), 'id');

    expect($grades())->toBe([3])
        ->and($grades('?grade=5'))->toBe([3, 5]);

    $this->get('/uz/matematika?grade=5')->assertSee(e(__('maths.empty')), false);
    $this->actingAs(mathsAdmin());
    expect($grades())->toBe([3, 4]);
});

it('filters the list by the grade alone', function (): void {
    $html = (string) $this->get('/uz/matematika')->assertOk()->getContent();

    expect($html)->toContain('name="grade"')->not->toContain('name="subject"')->not->toContain('name="grade_other"');
});

it('leads the languages of the list to pages that answer', function (): void {
    $html = (string) $this->get('/uz/matematika')->assertOk()->getContent();
    preg_match_all('/href="([^"]+)"\s+x-bind:href="localeHref/', $html, $links);
    $paths = array_unique(array_map(fn (string $link): string => (string) parse_url($link, PHP_URL_PATH), $links[1]));

    expect($paths)->toHaveCount(count(Localization::enabledLocales()))->toContain('/uz/matematika', '/ru/games/tug-of-war/math')
        ->and($html)->not->toContain('hreflang="ru"');

    foreach ($paths as $path) {
        $this->get($path)->assertOk();
    }
});

it('shows the way to the slides only while a published lesson belongs to the topic', function (): void {
    config()->set('edugames.lessons.enabled', true);
    $button = '/uz/lessons/sinov-darsi';
    $page = fn (): string => (string) $this->get('/uz/matematika/birinchi')->assertOk()->getContent();
    $lesson = ListedLesson::create('sinov-darsi', ['article' => 'birinchi', 'status' => Lesson::STATUS_DRAFT]);

    expect($page())->not->toContain($button)
        ->not->toContain(e(__('lessons.page.view')))
        ->not->toContain('id="maths-more"');

    $lesson->update(['status' => Lesson::STATUS_PUBLISHED]);
    $html = $page();

    expect(substr_count($html, $button.'"'))->toBe(2)
        ->and($html)->toContain(e(__('lessons.page.view')))
        ->and(Str::after($html, 'id="maths-more"'))->toContain($button)->toContain(e(__('lessons.page.all_slides')));
});

it('shows the neighbours as the cards of the list, each under its word', function (): void {
    mathsLessons($this->root, ['birinchi' => true, 'ikkinchi' => true, 'qoralama' => false, 'uchinchi' => true]);
    $more = Str::after((string) $this->get('/uz/matematika/ikkinchi')->assertOk()->getContent(), 'id="maths-more"');

    expect(mathsListed($more))->toBe(['birinchi', 'uchinchi'])
        ->and(strpos($more, __('maths.previous')))->toBeLessThan(strpos($more, 'data-maths-card="birinchi"'))
        ->and(strpos($more, 'data-maths-card="birinchi"'))->toBeLessThan(strpos($more, __('maths.next')))
        ->and(strpos($more, __('maths.next')))->toBeLessThan(strpos($more, 'data-maths-card="uchinchi"'));
});

it('says the first paragraph once, in the head and without the backticks', function (): void {
    mathsChange($this->root, 'birinchi', ['answer' => ['Javob `17 : 5` misolida.', 'Ikkinchi gap.']]);
    $page = Str::after((string) $this->get('/uz/matematika/birinchi')->assertOk()->getContent(), '<h1');

    expect(substr_count(strip_tags($page), 'Javob 17 : 5 misolida.'))->toBe(1)
        ->and($page)->toContain('Javob 17 : 5 misolida.')
        ->and(substr_count($page, 'Ikkinchi gap.'))->toBe(1)
        ->and(strpos($page, 'Ikkinchi gap.'))->toBeGreaterThan(strpos($page, 'maths-body'));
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
