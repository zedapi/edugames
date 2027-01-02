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
use App\Services\Lessons\LessonStats;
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
    preg_match_all('#data-lesson-card="([a-z0-9-]+)"#', $html, $cards);

    return $cards[1];
}

/**
 * @return array<string, string>
 */
function lessonPagesApplied(string $html): array
{
    preg_match_all('#<li>\s*<a\s+href="([^"]+)"[^>]*aria-label="([^"]+) filtrini olib tashlash"#', $html, $links);

    return array_combine(
        array_map(html_entity_decode(...), $links[2]),
        array_map(fn (string $link): string => Str::after(html_entity_decode($link), 'https://edugames.uz'), $links[1]),
    );
}

/**
 * @return array{grades: list<string>, subjects: array<string, list<int>>}
 */
function lessonPagesOffered(string $path): array
{
    $page = test()->get('https://edugames.uz'.$path)->assertOk();

    return [
        'grades' => array_column($page->viewData('gradeOptions'), 'name', 'id'),
        'subjects' => array_column($page->viewData('subjectCatalog'), 'grade_ids', 'id'),
    ];
}

function lessonPagesOpened(string $slug, int $total, string $metric = 'present', int $daysAgo = 0): void
{
    DB::table('lesson_daily_stats')->insert([
        'stat_date' => now()->subDays($daysAgo)->toDateString(),
        'lesson_id' => Lesson::query()->where('slug', $slug)->sole()->getKey(),
        'metric' => $metric,
        'total' => $total,
    ]);
}

/**
 * @return list<string>
 */
function lessonPagesChips(string $html, string $slug): array
{
    $card = Str::before(Str::after($html, 'data-lesson-card="'.$slug.'"'), '</article>');
    preg_match_all('#<span class="min-w-0 truncate">([^<]+)</span>#', $card, $chips);

    return array_map(html_entity_decode(...), $chips[1]);
}

function lessonPagesStatus(string $slug, string $status): void
{
    Lesson::query()->where('slug', $slug)->sole()->update(['status' => $status]);
    app(LessonCatalog::class)->forgetPublishedCount('uz');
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
    file_put_contents($root.'/uz/index.json', json_encode(['published' => true, 'topics' => [$slug]]));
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
        ->and(lessonPagesHtml('/uz/lessons'))->not->toContain('dashboard-surface-footer');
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

it('leads the other languages to the games while the lessons are in Uzbek only', function (string $path): void {
    foreach (['bir', 'ikki', 'uch'] as $slug) {
        ListedLesson::create($slug);
    }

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

it('lists the most opened lesson first and then the one changed last', function (): void {
    $this->travelTo('2026-12-27 12:00:00');
    foreach (['eski' => 5, 'yangi' => 1, 'orta' => 3, 'kop' => 9] as $slug => $days) {
        $lesson = ListedLesson::create($slug, grade: $slug === 'orta' ? 2 : 3);
        DB::table('lessons')->where('id', $lesson->getKey())->update(['updated_at' => now()->subDays($days)]);
    }
    $twin = ListedLesson::create('egizak');
    DB::table('lessons')->where('id', $twin->getKey())->update(['updated_at' => now()->subDay()]);

    expect(lessonPagesCards(lessonPagesHtml('/uz/lessons')))->toBe(['egizak', 'yangi', 'orta', 'eski', 'kop']);

    lessonPagesOpened('kop', 7);
    lessonPagesOpened('kop', 8, daysAgo: 400);
    lessonPagesOpened('eski', 14);
    lessonPagesOpened('yangi', 900, 'finish');

    expect(lessonPagesCards(lessonPagesHtml('/uz/lessons')))->toBe(['kop', 'eski', 'egizak', 'yangi', 'orta'])
        ->and(lessonPagesCards(lessonPagesHtml('/uz/lessons?grade=3')))->toBe(['kop', 'eski', 'egizak', 'yangi']);
});

it('shows on every card and on the lesson page how often the lesson was opened', function (): void {
    ListedLesson::create('bir', ['quarter' => 2, 'slides_count' => 16]);
    ListedLesson::create('ikki', subject: 'ona_tili');
    lessonPagesOpened('bir', 1234, daysAgo: 60);
    lessonPagesOpened('bir', 1);
    lessonPagesOpened('bir', 50, 'print');
    $chips = ['16 ta slayd', '40 daqiqa', "1\u{00A0}235 marta ochilgan", '3-sinf', 'Matematika', '2-chorak', 'Muallif: EduGames.uz'];
    $html = lessonPagesHtml('/uz/lessons');
    $lesson = lessonPagesHtml('/uz/lessons/bir');
    preg_match_all('#<span data-chip[^>]*>(.*?)</span>#s', Str::before(Str::after($lesson, '<h1'), 'Muallif:'), $shown);

    expect(lessonPagesChips($html, 'bir'))->toBe($chips)
        ->and(lessonPagesChips($html, 'ikki')[2])->toBe('0 marta ochilgan')
        ->and(lessonPagesChips(lessonPagesHtml('/uz/lessons/ikki'), 'bir'))->toBe($chips)
        ->and(array_map(fn (string $chip): string => trim(strip_tags($chip)), $shown[1]))->toBe(array_slice($chips, 0, 6))
        ->and($html)->toContain('href="https://edugames.uz/uz/lessons/bir/present"')
        ->and(substr_count($html, 'href="https://edugames.uz/uz/lessons/bir"'))->toBe(2);
});

it('counts the opens with one grouped query on each page', function (string $path): void {
    foreach (range(1, 5) as $number) {
        ListedLesson::create('dars-'.$number);
        lessonPagesOpened('dars-'.$number, $number);
    }
    DB::enableQueryLog();
    lessonPagesHtml($path);
    $counts = array_filter(array_column(DB::getQueryLog(), 'query'), fn (string $query): bool => str_contains($query, 'lesson_daily_stats'));

    expect($counts)->toHaveCount(1)
        ->and(implode('', $counts))->toContain('group by');
})->with(['/uz/lessons', '/uz/lessons/dars-3']);

it('adds up the days of the opens only', function (): void {
    ListedLesson::create('bir');
    ListedLesson::create('ikki');
    lessonPagesOpened('bir', 2);
    lessonPagesOpened('bir', 3, daysAgo: 90);
    lessonPagesOpened('bir', 40, 'lock');
    $catalog = app(LessonCatalog::class);
    $cards = array_column($catalog->listed('uz', null), null, 'slug');

    expect(app(LessonStats::class)->opens(array_values($cards)))->toBe([$cards['bir']->id => 5]);
});

it('filters by the grade, by the subject alone and by both and offers only what is published', function (): void {
    ListedLesson::create('bir', grade: 1);
    ListedLesson::create('ikki', grade: 2);
    ListedLesson::create('uch', grade: 2, subject: 'ona_tili');
    ListedLesson::create('tort', ['status' => Lesson::STATUS_WITHDRAWN], 4);
    $offered = ['grades' => [1 => '1-sinf', 2 => '2-sinf'], 'subjects' => ['matematika' => [1, 2], 'ona_tili' => [2]]];
    $grade = lessonPagesHtml('/uz/lessons?grade=2');
    $subject = lessonPagesHtml('/uz/lessons?subject=matematika');
    $both = lessonPagesHtml('/uz/lessons?grade=2&subject=ona_tili');

    expect(lessonPagesOffered('/uz/lessons'))->toEqual($offered)
        ->and(lessonPagesOffered('/uz/lessons?grade=2&subject=ona_tili'))->toEqual($offered)
        ->and(lessonPagesApplied(lessonPagesHtml('/uz/lessons')))->toBe([])
        ->and(lessonPagesCards($grade))->toBe(['uch', 'ikki'])
        ->and(lessonPagesApplied($grade))->toBe(['2-sinf' => '/uz/lessons'])
        ->and(lessonPagesCards($subject))->toBe(['ikki', 'bir'])
        ->and(lessonPagesApplied($subject))->toBe(['Matematika' => '/uz/lessons'])
        ->and(lessonPagesCards($both))->toBe(['uch'])
        ->and(lessonPagesApplied($both))->toBe(['2-sinf' => '/uz/lessons', 'Ona tili' => '/uz/lessons?grade=2'])
        ->and($both)->toContain('allowGradeOther: false')
        ->not->toContain('name="language"')
        ->not->toContain('name="tab"')
        ->not->toContain('name="grade_other"')
        ->not->toContain('tabUrl(');
});

it('ignores an unknown choice', function (string $query): void {
    ListedLesson::create('bir');
    ListedLesson::create('ikki');
    $html = lessonPagesHtml('/uz/lessons?'.$query);

    expect(lessonPagesCards($html))->toBe(['ikki', 'bir'])
        ->and(lessonPagesApplied($html))->toBe([])
        ->and(lessonPagesOffered('/uz/lessons?'.$query)['grades'])->toBe([3 => '3-sinf']);
})->with(['grade=99', 'grade=0', 'grade=-3', 'grade=02', 'grade[]=3', 'subject=xyz', 'subject[]=ona_tili', 'grade=&subject=']);

it('answers a choice without lessons with the empty state', function (string $query, array $applied): void {
    ListedLesson::create('bir');
    $html = lessonPagesHtml('/uz/lessons?'.$query);
    $empty = Str::before(Str::after($html, 'dashboard-empty-state'), '</section>');

    expect($html)->toContain('dashboard-empty-state')
        ->and($empty)->toContain('Dars topilmadi')
        ->toContain('href="https://edugames.uz/uz/lessons"')
        ->toContain('Tozalash')
        ->and(array_keys(lessonPagesApplied($html)))->toBe($applied)
        ->and(lessonPagesCards($html))->toBe([])
        ->and(lessonPagesHtml('/uz/lessons'))->not->toContain('dashboard-empty-state');
})->with([['grade=9', ['9-sinf']], ['subject=ona_tili', ['Ona tili']], ['grade=3&subject=ona_tili', ['3-sinf', 'Ona tili']]]);

it('offers the chosen grade in the picker although no lesson stands in it', function (): void {
    ListedLesson::create('bir');
    ListedLesson::create('ikki', grade: 11);
    $path = '/uz/lessons?grade=9';

    expect(lessonPagesOffered($path)['grades'])->toBe([3 => '3-sinf', 9 => '9-sinf', 11 => '11-sinf'])
        ->and(array_keys(lessonPagesApplied(lessonPagesHtml($path))))->toBe(['9-sinf'])
        ->and(lessonPagesOffered('/uz/lessons?grade=3')['grades'])->toBe([3 => '3-sinf', 11 => '11-sinf']);
});

it('hands a subject without a grade to the picker and only then', function (): void {
    ListedLesson::create('bir');

    expect(lessonPagesHtml('/uz/lessons?subject=matematika'))->toContain("waitingSubject: 'matematika'")
        ->and(lessonPagesHtml('/uz/lessons'))->not->toContain('waitingSubject')
        ->and(lessonPagesHtml('/uz/lessons?grade=3&subject=matematika'))->not->toContain('waitingSubject');
});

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

    expect($guest)->not->toContain('data-lesson-draft')->not->toContain('qoralama')->not->toContain('olingan')->not->toContain('4-sinf')
        ->and(app(LessonCatalog::class)->publishedCount('uz'))->toBe(1)
        ->and(SearchDocument::query()->where('category', 'lessons')->pluck('url')->all())->toBe(['/uz/lessons/bir']);

    foreach (['qoralama', 'olingan'] as $slug) {
        $this->get('/uz/lessons/'.$slug)->assertNotFound();
        $this->get('/lessons/'.$slug)->assertNotFound();
        $this->actingAs(lessonPagesPerson(true))->get('/uz/lessons/'.$slug)->assertNotFound();
        auth()->logout();
    }

    $this->actingAs(lessonPagesEditor());
    $html = lessonPagesHtml('/uz/lessons');

    expect(lessonPagesCards($html))->toEqualCanonicalizing(['qoralama', 'bir'])
        ->and(substr_count($html, 'data-lesson-draft'))->toBe(1)
        ->and(lessonPagesOffered('/uz/lessons')['grades'])->toBe([3 => '3-sinf'])
        ->and(lessonPagesHtml('/uz/lessons/qoralama'))->toContain('<meta name="robots" content="noindex, nofollow">')
        ->toContain('data-lesson-draft')
        ->not->toContain('datePublished');
    $this->get('/uz/lessons/olingan')->assertNotFound();
});

it('has no list for a visitor while nothing is published', function (): void {
    $this->get('/uz/lessons')->assertNotFound();
    ListedLesson::create('qoralama', ['status' => Lesson::STATUS_DRAFT, 'published_at' => null]);

    $this->get('/uz/lessons')->assertNotFound();
    $this->get('/lessons')->assertNotFound();
    $this->actingAs(lessonPagesEditor())->get('/uz/lessons')->assertOk()->assertSee('data-lesson-draft', false);
});

it('gives every lesson the same card and starts it from there', function (): void {
    foreach (['bir', 'ikki', 'uch', 'tort', 'besh'] as $slug) {
        ListedLesson::create($slug);
    }
    $html = lessonPagesHtml('/uz/lessons');

    expect(substr_count($html, 'data-lesson-card='))->toBe(5)
        ->and(substr_count($html, e(__('lessons.page.start'))))->toBe(5)
        ->and(substr_count($html, e(__('lessons.page.view'))))->toBe(5)
        ->and(substr_count(Str::between($html, 'dashboard-surface-body', 'dashboard-surface-footer'), 'loading="lazy"'))->toBe(1)
        ->and(substr_count($html, '<h1'))->toBe(1);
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
        ->and(lessonPagesCards(lessonPagesHtml('/uz/lessons')))->toHaveCount(24);
});

it('never reads the closed document for the list', function (): void {
    ListedLesson::create('bir');
    DB::enableQueryLog();
    app(LessonCatalog::class)->listed('uz', null);
    $lessons = collect(DB::getQueryLog())->pluck('query')->first(fn (string $query): bool => str_contains($query, 'JSON_EXTRACT'));

    expect($lessons)->toContain("'$.art'")->toContain("'$.slides[0].art'")
        ->and(substr_count($lessons, 'document'))->toBe(2);
});

it('asks for the font of the chips together with the stylesheet of a lesson page', function (): void {
    ListedLesson::create('bir');
    $html = lessonPagesHtml('/uz/lessons/bir');

    expect(preg_match_all('#<link rel="preload" href="[^"]+/Onest-Medium[^"/]*\.woff2" as="font" type="font/woff2" crossorigin>#', $html))->toBe(1)
        ->and(substr_count($html, 'as="font"'))->toBe(1)
        ->and(lessonPagesHtml('/uz/lessons'))->not->toContain('as="font"');
});

it('keeps the card whole when the picture is missing', function (): void {
    ListedLesson::create('bir', cover: null);
    ListedLesson::create('ikki', subject: 'ona_tili', cover: '../../favicon.svg');
    ListedLesson::create('uch');
    $html = lessonPagesHtml('/uz/lessons');

    expect(substr_count($html, 'data-lesson-card='))->toBe(3)
        ->and(substr_count($html, '/images/lessons/cards/'))->toBe(1)
        ->and($html)->not->toContain('../favicon')->not->toContain('yoq-rasm');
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

it('offers the next two lessons, those of the grade first, and leaves an empty part out', function (): void {
    ListedLesson::create('boshqa', grade: 4);
    expect(lessonPagesHtml('/uz/lessons/boshqa'))->not->toContain(e(__('lessons.page.more')));

    foreach (range(1, 4) as $place) {
        ListedLesson::create('dars-'.$place, ['position' => $place]);
    }
    ListedLesson::create('qoralama', ['status' => Lesson::STATUS_DRAFT, 'position' => 2]);

    expect(lessonPagesCards(lessonPagesHtml('/uz/lessons/dars-1')))->toBe(['dars-2', 'dars-3'])
        ->and(lessonPagesCards(lessonPagesHtml('/uz/lessons/dars-3')))->toBe(['dars-4', 'dars-2'])
        ->and(lessonPagesCards(lessonPagesHtml('/uz/lessons/boshqa')))->toBe(['dars-1', 'dars-2']);
});

it('keeps the count for a while, forgets it on request and survives a broken cache', function (): void {
    foreach (['bir', 'ikki', 'uch'] as $slug) {
        ListedLesson::create($slug);
    }
    $catalog = app(LessonCatalog::class);
    expect($catalog->opensSection('uz'))->toBeTrue();

    DB::table('lessons')->where('slug', 'uch')->update(['status' => Lesson::STATUS_WITHDRAWN]);
    expect($catalog->opensSection('uz'))->toBeTrue();

    $catalog->forgetPublishedCount('uz');
    expect($catalog->opensSection('uz'))->toBeFalse()->and($catalog->publishedCount('uz'))->toBe(2);

    DB::transaction(function () use ($catalog): void {
        DB::table('lessons')->where('slug', 'uch')->update(['status' => Lesson::STATUS_PUBLISHED]);
        $catalog->forgetPublishedCount('uz');
        expect(Cache::get('lessons:published-count:uz'))->toBe(2);
    });
    expect($catalog->opensSection('uz'))->toBeTrue();

    Cache::shouldReceive('remember')->andThrow(new RuntimeException('cache down'));
    Cache::shouldReceive('forget')->andThrow(new RuntimeException('cache down'));
    $catalog->forgetPublishedCount('uz');
    expect($catalog->publishedCount('uz'))->toBe(3);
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
