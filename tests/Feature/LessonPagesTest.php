<?php

use App\Helpers\MenuHelper;
use App\Models\ContentSet;
use App\Models\Lesson;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\SearchDocument;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Lessons\LessonAccess;
use App\Services\Lessons\LessonCatalog;
use App\Services\Search\SearchDocumentIndexer;
use App\Services\Search\SearchService;
use App\Support\Localization;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use Tests\Support\ListedLesson;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.lessons.enabled', true);
    config()->set('edugames.seo.index', true);
    config()->set('app.public_url', 'https://edugames.uz');
    $this->root = null;
});

afterEach(function (): void {
    if (is_string($this->root)) {
        File::deleteDirectory($this->root);
    }
});

function lessonPagesPerson(bool $withFeature): User
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->create(['code' => 'reja-'.Str::lower(Str::random(6)), 'name' => 'Reja', 'price' => 1000, 'duration_days' => 30, 'is_active' => true]);

    if ($withFeature) {
        PlanFeature::query()->create(['plan_id' => $plan->getKey(), 'feature_key' => LessonAccess::FEATURE_KEY, 'unlimited' => true]);
    }

    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
        'ends_at' => now()->addMonth(),
    ]);

    return $user;
}

function lessonPagesEditor(): User
{
    test()->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->givePermissionTo(config('admin.permissions.content_manage'));

    return $user;
}

function lessonPagesHtml(string $path): string
{
    return (string) test()->get('https://edugames.uz'.$path)->assertOk()->getContent();
}

/**
 * @return list<string>
 */
function lessonPagesCards(string $html): array
{
    preg_match_all('#href="https://edugames\.uz/uz/lessons/([a-z0-9-]+)" class="lessons-card"#', $html, $cards);

    return $cards[1];
}

/**
 * @return array<string, string>
 */
function lessonPagesChoices(string $html, string $name): array
{
    if (preg_match('#<nav class="lessons-choices" aria-label="'.$name.'".*?</nav>#s', $html, $row) !== 1) {
        return [];
    }

    preg_match_all('#<a href="([^"]+)"[^>]*>([^<]+)</a>#', $row[0], $links);

    return array_combine(
        array_map(html_entity_decode(...), $links[2]),
        array_map(fn (string $link): string => Str::after(html_entity_decode($link), 'https://edugames.uz'), $links[1]),
    );
}

function lessonPagesStatus(string $slug, string $status): void
{
    Lesson::query()->where('slug', $slug)->sole()->update(['status' => $status]);
    app(LessonCatalog::class)->forgetPublishedCount();
}

/**
 * @return array<string, bool>
 */
function lessonPagesSection(): array
{
    app()->setLocale('uz');

    return [
        'menu' => str_contains(lessonPagesHtml('/uz/about'), __('navigation.lessons')),
        'category' => in_array(SearchDocumentIndexer::CATEGORY_LESSONS, SearchService::types(), true),
        'result' => test()->getJson('/api/search?q=Sinov&locale=uz')->json('totals.lessons') !== null,
        'suggestion' => str_contains((string) test()->get('/uz/search')->getContent(), '/uz/lessons'),
        'sitemap list' => str_contains(lessonPagesHtml('/sitemap.xml'), '<loc>https://edugames.uz/uz/lessons</loc>'),
        'sitemap lesson' => str_contains(lessonPagesHtml('/sitemap.xml'), '<loc>https://edugames.uz/uz/lessons/bir</loc>'),
        'list index' => ! str_contains(lessonPagesHtml('/uz/lessons'), 'noindex'),
        'lesson index' => ! str_contains(lessonPagesHtml('/uz/lessons/bir'), 'noindex'),
    ];
}

function lessonPagesMaths(string $slug, bool $published): string
{
    $root = sys_get_temp_dir().'/lesson-pages-'.bin2hex(random_bytes(6));
    File::makeDirectory($root.'/uz/topics', 0755, true);
    $topic = json_decode((string) file_get_contents(resource_path('data/maths/uz/topics/qoldiqli-bolish.json')), true);
    file_put_contents($root.'/uz/topics/'.$slug.'.json', json_encode(array_replace($topic, ['slug' => $slug, 'published' => $published, 'heading' => 'Sinov maqolasi'])));
    file_put_contents($root.'/uz/index.json', json_encode(['topics' => [$slug]]));
    config()->set('edugames.maths.content_path', $root.'/uz');
    app()->forgetScopedInstances();

    return $root;
}

it('keeps every closed text from a person without full access', function (string $who): void {
    foreach (['bir', 'ikki', 'uch'] as $slug) {
        ListedLesson::create($slug);
    }

    if ($who !== 'guest') {
        $this->actingAs($who === 'plan without lessons' ? lessonPagesPerson(false) : User::factory()->create(['email_verified_at' => now()]));
    }

    $lesson = $this->get('/uz/lessons/bir')->assertOk();
    $html = (string) $lesson->getContent();
    $surfaces = [
        'lesson' => $html,
        'list' => (string) $this->get('/uz/lessons')->assertOk()->getContent(),
        'sitemap' => (string) $this->get('/sitemap.xml')->assertOk()->getContent(),
        'index' => SearchDocument::query()->get()->makeVisible(['search_blob', 'search_title'])->toJson(),
        'search' => (string) $this->getJson('/api/search?q=Sinov&locale=uz')->assertOk()->getContent(),
        'search page' => (string) $this->get('/uz/search?q=Sinov')->assertOk()->getContent(),
        'closed search' => json_encode($this->getJson('/api/search?q='.ListedLesson::CLOSED.'&locale=uz')->json('results')),
    ];

    expect(substr_count($html, 'data-slide='))->toBe(4)
        ->and($html)->toContain(ListedLesson::OPEN)
        ->toContain(e(__('lessons.page.open_slides', ['count' => 4])))
        ->toContain(e(__('lessons.page.more_slides', ['count' => 5])))
        ->toContain('1 ta savol')
        ->toContain(e(__('lessons.page.unlock')))
        ->not->toContain('print=plan')
        ->and((string) $lesson->headers->get('Cache-Control'))->not->toContain('no-store')
        ->and($surfaces['index'])->toContain('Sinov bir')
        ->and($surfaces['search'])->toContain('Sinov bir');

    foreach ($surfaces as $name => $body) {
        expect(stripos($body, ListedLesson::CLOSED))->toBeFalse($name)
            ->and(preg_match('/'.substr((string) ListedLesson::CLOSED_NUMBER, 0, 5).'\d/', $body))->toBe(0, $name);
    }
})->with(['guest', 'no plan', 'plan without lessons']);

it('gives the whole lesson to a person with access and keeps it out of every cache', function (): void {
    ListedLesson::create('bir');
    $this->actingAs(lessonPagesPerson(true));

    $response = $this->get('/uz/lessons/bir')->assertOk();
    $html = (string) $response->getContent();

    expect(substr_count($html, 'data-slide='))->toBe(9)
        ->and(substr_count($html, '/uz/lessons/bir/present?print=plan"'))->toBe(2)
        ->and($html)->toContain(ListedLesson::CLOSED.' sarlavha 9')
        ->toContain(e(__('lessons.page.all_slides')))
        ->not->toContain(e(__('lessons.page.unlock')))
        ->and((string) $response->headers->get('Cache-Control'))->toContain('no-store')->toContain('private')
        ->and(lessonPagesHtml('/uz/lessons'))->not->toContain('lessons-foot');
});

it('says how many slides are open from the configuration', function (): void {
    config()->set('edugames.lessons.open_slides', 3);
    ListedLesson::create('bir');

    expect(lessonPagesHtml('/uz/lessons'))->toContain('Har darsning birinchi 3 ta slaydi hammaga ochiq.')
        ->toContain('https://edugames.uz/uz/pricing')
        ->and(substr_count(lessonPagesHtml('/uz/lessons/bir'), 'data-slide='))->toBe(3);
});

it('answers 404 and names lessons nowhere while the section is switched off', function (): void {
    foreach (['bir', 'ikki', 'uch'] as $slug) {
        ListedLesson::create($slug, ['article' => 'sinov-mavzu']);
    }
    $this->root = lessonPagesMaths('sinov-mavzu', true);
    config()->set('edugames.lessons.enabled', false);
    app()->setLocale('uz');

    foreach (['/uz/lessons', '/uz/lessons/bir', '/lessons', '/lessons/bir', '/lessons/bir/present'] as $path) {
        $this->get($path)->assertNotFound();
    }

    $this->actingAs(lessonPagesEditor())->get('/uz/lessons')->assertNotFound();
    auth()->logout();

    expect(array_column(MenuHelper::getContentItems(), 'icon'))->not->toContain('presentation')
        ->and(SearchService::types())->not->toContain('lessons')
        ->and($this->getJson('/api/search?q=Sinov&locale=uz')->json('totals'))->not->toHaveKey('lessons')
        ->and(lessonPagesHtml('/sitemap.xml'))->not->toContain('/lessons')
        ->and(lessonPagesHtml('/uz/matematika/sinov-mavzu'))->not->toContain('/lessons');
});

it('opens and closes the section with one rule', function (): void {
    ListedLesson::create('bir');
    ListedLesson::create('ikki');
    $closed = lessonPagesSection();

    ListedLesson::create('uch', ['status' => Lesson::STATUS_DRAFT]);
    $withDraft = lessonPagesSection();

    lessonPagesStatus('uch', Lesson::STATUS_PUBLISHED);
    $open = lessonPagesSection();

    lessonPagesStatus('uch', Lesson::STATUS_WITHDRAWN);
    $again = lessonPagesSection();

    expect(array_unique(array_values($closed)))->toBe([false])
        ->and(array_unique(array_values($withDraft)))->toBe([false])
        ->and(array_unique(array_values($open)))->toBe([true])
        ->and(array_unique(array_values($again)))->toBe([false]);
});

it('puts the section after the games and only in Uzbek', function (): void {
    foreach (['bir', 'ikki', 'uch'] as $slug) {
        ListedLesson::create($slug);
    }
    app()->setLocale('uz');

    expect(array_slice(array_column(MenuHelper::getContentItems(), 'icon'), 0, 2))->toBe(['game', 'presentation'])
        ->and(MenuHelper::getContentItems()[1])->toMatchArray(['name' => 'Darslar', 'path' => '/uz/lessons', 'active_paths' => ['/uz/lessons']]);

    foreach (['en', 'ru', 'de', 'es'] as $locale) {
        app()->setLocale($locale);
        $html = lessonPagesHtml('/'.$locale.'/about');

        expect(array_column(MenuHelper::getContentItems(), 'icon'))->not->toContain('presentation')
            ->and($html)->not->toContain('/lessons')
            ->and((string) $this->get('/'.$locale.'/search?q=Sinov')->assertOk()->getContent())->not->toContain('/lessons');
    }

    $this->actingAs(User::factory()->create());
    app()->setLocale('uz');

    expect(array_slice(array_column(MenuHelper::getContentItems(), 'icon'), 0, 3))->toBe(['game', 'folder', 'presentation']);
});

it('exists in Uzbek only and leads the other languages to the games', function (string $path): void {
    ListedLesson::create('bir');

    foreach (['en', 'ru', 'de', 'es'] as $locale) {
        $this->get('/'.$locale.$path)->assertNotFound();
    }

    $html = lessonPagesHtml('/uz'.$path);
    preg_match_all('/<link rel="alternate" hreflang="([^"]+)" href="([^"]+)">/', $html, $alternates);
    preg_match_all('/href="([^"]+)"\s+x-bind:href="localeHref/', $html, $links);
    $menu = array_values(array_unique(array_map(fn (string $link): string => (string) parse_url($link, PHP_URL_PATH), $links[1])));

    expect(array_unique($alternates[1]))->toBe(['uz', 'x-default'])
        ->and(array_values(array_unique($alternates[2])))->toBe(['https://edugames.uz/uz'.$path])
        ->and($menu)->toEqualCanonicalizing([
            '/uz'.$path,
            ...array_map(fn (string $locale): string => '/'.$locale.'/games', array_values(array_diff(Localization::enabledLocales(), ['uz']))),
        ]);
})->with(['/lessons', '/lessons/bir']);

it('lists lessons in the order of the school year', function (): void {
    ListedLesson::create('g3', grade: 3);
    ListedLesson::create('g2-q2-p1', ['quarter' => 2, 'position' => 1], 2);
    ListedLesson::create('g2-q1-none-b', ['position' => null], 2, 'ona_tili');
    ListedLesson::create('g2-q1-p5-reading', ['position' => 5], 2, 'oqish_savodxonligi');
    ListedLesson::create('g2-q1-none-a', ['position' => null], 2);
    ListedLesson::create('g2-q1-p5-maths', ['position' => 5], 2);
    ListedLesson::create('g2-q1-p5-maths-later', ['position' => 5], 2);
    ListedLesson::create('g2-q1-p2', ['position' => 2], 2, 'ona_tili');
    ListedLesson::create('newest', ['published_at' => now()->addMinute()], 4);

    $second = ['g2-q1-p2', 'g2-q1-p5-maths', 'g2-q1-p5-maths-later', 'g2-q1-p5-reading', 'g2-q1-none-a', 'g2-q1-none-b', 'g2-q2-p1'];

    expect(lessonPagesCards(lessonPagesHtml('/uz/lessons')))->toBe([...$second, 'g3'])
        ->and(lessonPagesCards(lessonPagesHtml('/uz/lessons?grade=2')))->toBe($second)
        ->and(lessonPagesCards(lessonPagesHtml('/uz/lessons?grade=2&subject=ona_tili')))->toBe(['g2-q1-p2', 'g2-q1-none-b']);
});

it('offers a button only for what is published and drops a subject the grade does not have', function (): void {
    ListedLesson::create('bir', grade: 1);
    ListedLesson::create('ikki', grade: 2);
    ListedLesson::create('uch', grade: 2, subject: 'ona_tili');
    ListedLesson::create('tort', ['status' => Lesson::STATUS_WITHDRAWN], 4);

    $all = lessonPagesHtml('/uz/lessons');
    $chosen = lessonPagesHtml('/uz/lessons?grade=2&subject=ona_tili');

    expect(lessonPagesChoices($all, 'Sinf'))->toBe(['Hammasi' => '/uz/lessons', '1-sinf' => '/uz/lessons?grade=1', '2-sinf' => '/uz/lessons?grade=2'])
        ->and(lessonPagesChoices($all, 'Fan'))->toBe(['Hamma fanlar' => '/uz/lessons', 'Matematika' => '/uz/lessons?subject=matematika', 'Ona tili' => '/uz/lessons?subject=ona_tili'])
        ->and(lessonPagesChoices($chosen, 'Sinf'))->toBe(['Hammasi' => '/uz/lessons?subject=ona_tili', '1-sinf' => '/uz/lessons?grade=1', '2-sinf' => '/uz/lessons?grade=2&subject=ona_tili'])
        ->and(lessonPagesChoices($chosen, 'Fan'))->toBe(['Hamma fanlar' => '/uz/lessons?grade=2', 'Matematika' => '/uz/lessons?grade=2&subject=matematika', 'Ona tili' => '/uz/lessons?grade=2&subject=ona_tili'])
        ->and(substr_count($chosen, 'aria-current="true"'))->toBe(2)
        ->and(lessonPagesChoices(lessonPagesHtml('/uz/lessons?grade=1'), 'Fan'))->toBe([]);

    lessonPagesStatus('bir', Lesson::STATUS_WITHDRAWN);

    expect(lessonPagesChoices(lessonPagesHtml('/uz/lessons'), 'Sinf'))->toBe([]);
});

it('ignores an unknown choice', function (string $query): void {
    ListedLesson::create('bir');
    ListedLesson::create('ikki', ['published_at' => now()->subDay()]);

    expect(lessonPagesHtml('/uz/lessons?'.$query))->toContain('id="lessons-newest"')
        ->and(lessonPagesCards(lessonPagesHtml('/uz/lessons?'.$query)))->toBe(['ikki']);
})->with(['grade=99', 'grade=0', 'grade=-3', 'grade=02', 'grade[]=3', 'subject=xyz', 'subject[]=ona_tili', 'grade=&subject=']);

it('answers a choice without lessons with the empty state', function (string $query, string $text): void {
    ListedLesson::create('bir');
    $html = lessonPagesHtml('/uz/lessons?'.$query);

    expect($html)->toContain(e(__('lessons.page.'.$text)))
        ->toContain('orchard-think-v1.webp')
        ->not->toContain('id="lessons-newest"')
        ->and(lessonPagesCards($html))->toBe([]);
})->with([['grade=9', 'empty_grade'], ['subject=ona_tili', 'empty_subject'], ['grade=3&subject=ona_tili', 'empty_subject']]);

it('keeps every address with a choice out of the index', function (string $query): void {
    foreach (['bir', 'ikki', 'uch'] as $slug) {
        ListedLesson::create($slug);
    }

    expect(lessonPagesHtml('/uz/lessons?'.$query))->toContain('<link rel="canonical" href="https://edugames.uz/uz/lessons">')
        ->toContain('<meta name="robots" content="noindex, follow">')
        ->and(lessonPagesHtml('/uz/lessons'))->toContain('<link rel="canonical" href="https://edugames.uz/uz/lessons">')
        ->not->toContain('noindex')
        ->and(lessonPagesHtml('/sitemap.xml'))->not->toContain('grade=')->not->toContain('subject=');
})->with(['grade=3', 'subject=matematika', 'grade=3&subject=matematika', 'grade=9', 'grade=99']);

it('shows a draft to a content administrator only', function (): void {
    ListedLesson::create('bir');
    ListedLesson::create('qoralama', ['status' => Lesson::STATUS_DRAFT, 'published_at' => null], 4);
    ListedLesson::create('olingan', ['status' => Lesson::STATUS_WITHDRAWN], 4);

    $guest = lessonPagesHtml('/uz/lessons');

    expect($guest)->not->toContain('qoralama')->not->toContain('olingan')->not->toContain('4-sinf')
        ->and(app(LessonCatalog::class)->publishedCount())->toBe(1)
        ->and(SearchDocument::query()->where('category', 'lessons')->pluck('url')->all())->toBe(['/uz/lessons/bir']);

    foreach (['qoralama', 'olingan'] as $slug) {
        $this->get('/uz/lessons/'.$slug)->assertNotFound();
        $this->get('/lessons/'.$slug)->assertNotFound();
        $this->actingAs(lessonPagesPerson(true))->get('/uz/lessons/'.$slug)->assertNotFound();
        auth()->logout();
    }

    $this->actingAs(lessonPagesEditor());
    $html = lessonPagesHtml('/uz/lessons');

    expect(lessonPagesCards($html))->toBe(['qoralama'])
        ->and(substr_count($html, 'class="lessons-draft"'))->toBe(1)
        ->and(lessonPagesChoices($html, 'Sinf'))->toBe([])
        ->and(lessonPagesHtml('/uz/lessons/qoralama'))->toContain('<meta name="robots" content="noindex, nofollow">')
        ->toContain('class="lessons-draft"')
        ->not->toContain('datePublished');
    $this->get('/uz/lessons/olingan')->assertNotFound();
});

it('has no list for a visitor while nothing is published', function (): void {
    $this->get('/uz/lessons')->assertNotFound();
    ListedLesson::create('qoralama', ['status' => Lesson::STATUS_DRAFT, 'published_at' => null]);

    $this->get('/uz/lessons')->assertNotFound();
    $this->get('/lessons')->assertNotFound();
    $this->actingAs(lessonPagesEditor())->get('/uz/lessons')->assertOk()->assertSee('lessons-draft', false);
});

it('leads with the lesson published last and shows it once', function (): void {
    ListedLesson::create('eski', ['published_at' => now()->subDays(2)]);
    $alone = lessonPagesHtml('/uz/lessons');
    ListedLesson::create('yangi', ['published_at' => now()->subDay()]);

    expect($alone)->toContain('Sinov eski')->not->toContain('class="lessons-grid"');

    lessonPagesStatus('eski', Lesson::STATUS_WITHDRAWN);
    lessonPagesStatus('eski', Lesson::STATUS_PUBLISHED);
    $html = lessonPagesHtml('/uz/lessons');

    expect($html)->toContain('<h2 id="lessons-newest" class="lessons-lead__topic">Sinov yangi</h2>')
        ->and(lessonPagesCards($html))->toBe(['eski'])
        ->and(substr_count($html, 'lessons-button--solid'))->toBe(1);
});

it('asks the database the same number of times for three and for twenty-four lessons', function (): void {
    $count = function (): int {
        lessonPagesHtml('/uz/lessons');
        DB::flushQueryLog();
        DB::enableQueryLog();
        lessonPagesHtml('/uz/lessons');
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    foreach (range(1, 3) as $number) {
        ListedLesson::create('dars-'.$number, grade: $number);
    }
    $three = $count();

    foreach (range(4, 24) as $number) {
        ListedLesson::create('dars-'.$number, grade: $number % 4 + 1, subject: ['matematika', 'ona_tili', 'oqish_savodxonligi'][$number % 3]);
    }

    expect($count())->toBe($three)
        ->and(lessonPagesCards(lessonPagesHtml('/uz/lessons')))->toHaveCount(23);
});

it('never reads the closed document for the list', function (): void {
    ListedLesson::create('bir');
    DB::enableQueryLog();
    app(LessonCatalog::class)->listed(null);
    $lessons = collect(DB::getQueryLog())->pluck('query')->first(fn (string $query): bool => str_contains($query, 'JSON_EXTRACT'));

    expect($lessons)->toContain("'$.art'")->toContain("'$.slides[0].art'")
        ->and(substr_count($lessons, 'document'))->toBe(2);
});

it('crops a cover from its empty side only', function (array|string|null $free, ?string $side): void {
    $lesson = ListedLesson::create('bir', cover: 'orchard-cover-v1.webp');
    $document = $lesson->document;
    $document['art']['muqova']['free'] = $free;
    $lesson->forceFill(['document' => $document])->saveQuietly();

    foreach ($side === null ? ['/uz/lessons'] : ['/uz/lessons', '/uz/lessons/bir'] as $path) {
        $html = lessonPagesHtml($path);
        $side === null
            ? expect($html)->not->toContain('lessons-cover--heroes-')
            : expect($html)->toContain('lessons-cover--heroes-'.$side);
    }
})->with([
    'empty on the left' => [[3, 8, 44, 80], 'right'],
    'empty on the right' => [[56, 8, 42, 80], 'left'],
    'no zone' => [null, null],
    'broken zone' => ['left', null],
]);

it('shows the topic on the subject tone when the picture is missing', function (): void {
    ListedLesson::create('bir', cover: null);
    ListedLesson::create('ikki', ['published_at' => now()->subDay()], subject: 'ona_tili', cover: '../../favicon.svg');
    $html = lessonPagesHtml('/uz/lessons');

    expect(substr_count($html, 'class="lessons-cover__topic"'))->toBe(2)
        ->and($html)->toContain('lessons-cover--ona_tili')->not->toContain('../favicon')->not->toContain('yoq-rasm')
        ->and(lessonPagesHtml('/uz/lessons/bir'))->toContain('class="lessons-cover__topic"');
});

it('sends an address without a language to the Uzbek page', function (): void {
    ListedLesson::create('bir');

    foreach (['/lessons', '/lessons/bir', '/lessons/bir/present'] as $path) {
        $this->get($path.'?a=1', ['Accept-Language' => 'en'])->assertStatus(301)->assertRedirect('/uz'.$path.'?a=1');
    }

    $this->get('/lessons/yoq')->assertNotFound();
    $this->get('/lessons/yoq/present')->assertNotFound();
});

it('describes the lesson with true values', function (): void {
    ListedLesson::create('bir', ['published_at' => '2026-12-20 10:00:00'], subject: 'oqish_savodxonligi');
    $html = lessonPagesHtml('/uz/lessons/bir');
    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $html, $blocks);
    $items = collect($blocks[1])->map(fn (string $json): array => json_decode(trim($json), true, flags: JSON_THROW_ON_ERROR))->keyBy('@type');

    expect($html)->toContain('<title>'.e("Sinov bir: 3-sinf o'qish darsi uchun tayyor slaydlar").'</title>')
        ->and(substr_count($html, '<h1'))->toBe(1)
        ->and($items['LearningResource'])->toMatchArray([
            'name' => 'Sinov bir',
            'url' => 'https://edugames.uz/uz/lessons/bir',
            'image' => 'https://edugames.uz/images/lessons/orchard-cover-v1.webp',
            'inLanguage' => 'uz',
            'educationalLevel' => '3-sinf',
            'about' => "O'qish",
            'timeRequired' => 'PT40M',
            'isAccessibleForFree' => false,
        ])
        ->and($items['LearningResource']['datePublished'])->toStartWith('2026-12-20T10:00:00')
        ->and(array_column($items['BreadcrumbList']['itemListElement'], 'item'))->toBe([
            'https://edugames.uz/uz', 'https://edugames.uz/uz/lessons', 'https://edugames.uz/uz/lessons/bir',
        ]);
});

it('calls a lesson free only when a guest sees all of its slides', function (int $open, string $free): void {
    $lesson = ListedLesson::create('bir');
    $document = $lesson->document;
    $document['slides'] = array_slice($document['slides'], 0, 8);
    $lesson->update(['document' => $document, 'slides_count' => 8]);
    config(['edugames.lessons.open_slides' => $open]);

    $markup = '/"isAccessibleForFree":\s*'.$free.'\b/';

    expect(lessonPagesHtml('/uz/lessons/bir'))->toMatch($markup);
    $this->actingAs(lessonPagesPerson(true));
    expect(lessonPagesHtml('/uz/lessons/bir'))->toMatch($markup);
})->with(['one slide closed' => [7, 'false'], 'every slide open' => [8, 'true']]);

it('links the lesson and its article to each other while both are published', function (): void {
    ListedLesson::create('bir', ['article' => 'sinov-mavzu']);
    $this->root = lessonPagesMaths('sinov-mavzu', true);

    expect(lessonPagesHtml('/uz/lessons/bir'))->toContain('https://edugames.uz/uz/matematika/sinov-mavzu')->toContain('Sinov maqolasi')
        ->and(lessonPagesHtml('/uz/matematika/sinov-mavzu'))->toContain('href="https://edugames.uz/uz/lessons/bir"');

    lessonPagesStatus('bir', Lesson::STATUS_DRAFT);
    app()->forgetScopedInstances();
    expect(lessonPagesHtml('/uz/matematika/sinov-mavzu'))->not->toContain('/uz/lessons');

    lessonPagesStatus('bir', Lesson::STATUS_PUBLISHED);
    File::deleteDirectory($this->root);
    $this->root = lessonPagesMaths('sinov-mavzu', false);
    expect(lessonPagesHtml('/uz/lessons/bir'))->not->toContain('/uz/matematika/');
});

it('shows the game only when exactly its set is on this host', function (): void {
    $lesson = ListedLesson::create('bir');

    expect(lessonPagesHtml('/uz/lessons/bir'))->not->toContain('/games/tug-of-war/math')->not->toContain(e(__('lessons.page.game_text', ['count' => 30])));

    $owner = User::factory()->create(['id' => (int) config('edugames.official_sets.owner_id')]);
    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'subject_id' => $lesson->subject_id,
        'type' => GameContentService::SET_TYPE,
        'title' => 'Sinov toplami',
        'slug' => 'sinov-toplami',
        'language' => 'uz',
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'items_count' => 30,
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR, 'official_source' => ListedLesson::CLOSED.'-toplam', 'grade_ids' => [$lesson->grade_id]],
    ]);
    $html = lessonPagesHtml('/uz/lessons/bir');

    expect($html)->toContain(route('games.tug-of-war.play', ['locale' => 'uz', 'contentSet' => $set]))
        ->toContain('Arqon tortish, 30 ta savol')
        ->not->toContain(ListedLesson::CLOSED);
});

it('offers the next two lessons of the grade and leaves an empty part out', function (): void {
    foreach (range(1, 4) as $place) {
        ListedLesson::create('dars-'.$place, ['position' => $place]);
    }
    ListedLesson::create('boshqa', grade: 4);
    ListedLesson::create('qoralama', ['status' => Lesson::STATUS_DRAFT, 'position' => 2]);

    expect(lessonPagesCards(lessonPagesHtml('/uz/lessons/dars-1')))->toBe(['dars-2', 'dars-3'])
        ->and(lessonPagesCards(lessonPagesHtml('/uz/lessons/dars-3')))->toBe(['dars-4', 'dars-2'])
        ->and(lessonPagesHtml('/uz/lessons/boshqa'))->not->toContain(e(__('lessons.page.more')));
});

it('keeps the count for a while, forgets it on request and survives a broken cache', function (): void {
    foreach (['bir', 'ikki', 'uch'] as $slug) {
        ListedLesson::create($slug);
    }
    $catalog = app(LessonCatalog::class);
    expect($catalog->opensSection())->toBeTrue();

    DB::table('lessons')->where('slug', 'uch')->update(['status' => Lesson::STATUS_WITHDRAWN]);
    expect($catalog->opensSection())->toBeTrue();

    $catalog->forgetPublishedCount();
    expect($catalog->opensSection())->toBeFalse()->and($catalog->publishedCount())->toBe(2);

    DB::transaction(function () use ($catalog): void {
        DB::table('lessons')->where('slug', 'uch')->update(['status' => Lesson::STATUS_PUBLISHED]);
        $catalog->forgetPublishedCount();
        expect(Cache::get('lessons:published-count'))->toBe(2);
    });
    expect($catalog->opensSection())->toBeTrue();

    Cache::shouldReceive('remember')->andThrow(new RuntimeException('cache down'));
    Cache::shouldReceive('forget')->andThrow(new RuntimeException('cache down'));
    $catalog->forgetPublishedCount();
    expect($catalog->publishedCount())->toBe(3);
});

it('renews the sitemap when a lesson changes', function (): void {
    foreach (['bir', 'ikki', 'uch'] as $slug) {
        ListedLesson::create($slug);
    }
    $this->travelTo(now()->addDay()->startOfDay());
    lessonPagesHtml('/sitemap.xml');
    Lesson::query()->where('slug', 'ikki')->sole()->update(['title' => 'Boshqa sinov']);
    $xml = lessonPagesHtml('/sitemap.xml');

    expect(substr_count($xml, '/lessons/'))->toBe(3)
        ->and($xml)->toContain('<url><loc>https://edugames.uz/uz/lessons/ikki</loc><lastmod>'.now()->format('Y-m-d').'T00:00:00')
        ->toContain('<url><loc>https://edugames.uz/uz/lessons</loc><lastmod>'.now()->format('Y-m-d').'T00:00:00');
});

it('rebuilds the search documents of lessons', function (): void {
    ListedLesson::create('bir');
    SearchDocument::query()->delete();

    $this->artisan('search:rebuild')->expectsOutputToContain('lesson: created=1 deleted=0');
    $document = SearchDocument::query()->where('searchable_type', 'lesson')->sole();

    expect($document)->toMatchArray(['locale' => 'uz', 'category' => 'lessons', 'url' => '/uz/lessons/bir', 'icon' => 'presentation', 'title' => 'Sinov bir'])
        ->and($document->image_url)->toEndWith('/images/lessons/cards/orchard-cover-v1.webp')
        ->and($document->keywords)->toContain('Tushuntirish')
        ->and($document->search_blob)->toContain('sinf03');
});
