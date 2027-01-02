<?php

use App\Filament\Resources\Lessons\Pages\ListLessons;
use App\Helpers\MenuHelper;
use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\Lesson;
use App\Models\Plan;
use App\Models\PlanFeature;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Lessons\LessonAccess;
use App\Services\Lessons\LessonCatalog;
use App\Services\Lessons\LessonPublisher;
use App\Services\Lessons\LessonRatings;
use App\Services\Search\SearchDocumentIndexer;
use App\Services\Search\SearchService;
use App\Support\Localization;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Livewire\Livewire;
use Tests\Support\InventedLesson;
use Tests\Support\LanguageLesson;
use Tests\Support\ListedLesson;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.lessons.enabled', true);
    config()->set('edugames.lessons.rating_enabled', true);
    config()->set('edugames.seo.index', true);
    config()->set('app.public_url', 'https://edugames.uz');
});

dataset('lesson languages', ['uz', 'en', 'ru', 'de', 'es']);

function languageOf(string $language, string $slug, array $values = []): Lesson
{
    $values += ['title' => "Sinov {$slug}"];

    return $language === 'uz' ? ListedLesson::create($slug, $values) : LanguageLesson::create($language, $slug, $values);
}

function languageHtml(string $path): string
{
    return (string) test()->get('https://edugames.uz'.$path)->assertOk()->getContent();
}

function languageEditor(): User
{
    test()->seed(RolesAndPermissionsSeeder::class);
    $user = User::factory()->create(['email_verified_at' => now()]);
    $user->givePermissionTo(config('admin.permissions.content_manage'));

    return $user;
}

function languageSubscriber(): User
{
    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->create(['code' => 'trial-plan', 'name' => 'Plan', 'price' => 1000, 'duration_days' => 30, 'is_active' => true]);
    PlanFeature::query()->create(['plan_id' => $plan->getKey(), 'feature_key' => LessonAccess::FEATURE_KEY, 'unlimited' => true]);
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

/**
 * @return array<string, string>
 */
function languageSwitch(string $path): array
{
    preg_match_all('/href="([^"]+)"\s+x-bind:href="localeHref/', languageHtml($path), $links);
    $links = array_values(array_unique(array_map(fn (string $link): string => (string) parse_url(html_entity_decode($link), PHP_URL_PATH), $links[1])));

    return array_combine(array_map(fn (string $link): string => Str::before(ltrim($link, '/'), '/'), $links), $links);
}

/**
 * @return array<string, string>
 */
function languageAlternates(string $path): array
{
    preg_match_all('/<link rel="alternate" hreflang="([^"]+)" href="https:\/\/edugames\.uz([^"]+)">/', languageHtml($path), $found);

    return array_combine($found[1], $found[2]);
}

/**
 * @return array<string, bool>
 */
function languageSection(string $language): array
{
    app()->setLocale($language);

    return [
        'menu' => in_array("/{$language}/lessons", array_column(MenuHelper::getContentItems(), 'path'), true),
        'side' => str_contains(languageHtml("/{$language}/about"), "/{$language}/lessons\""),
        'overlay' => str_contains(languageHtml("/{$language}/about"), "x-show=\"result.type === 'lessons'\""),
        'category' => in_array(SearchDocumentIndexer::CATEGORY_LESSONS, SearchService::types($language), true),
        'result' => test()->getJson("/api/search?q=sinov&locale={$language}")->assertOk()->json('totals.lessons') !== null,
        'suggestion' => str_contains(languageHtml("/{$language}/search"), "/{$language}/lessons"),
        'sitemap list' => str_contains(languageHtml('/sitemap.xml'), "<loc>https://edugames.uz/{$language}/lessons</loc>"),
        'sitemap lesson' => str_contains(languageHtml('/sitemap.xml'), "<loc>https://edugames.uz/{$language}/lessons/one</loc>"),
    ];
}

it('has nothing in a language without published lessons', function (string $language): void {
    foreach (array_diff(['uz', 'en', 'ru', 'de', 'es'], [$language]) as $other) {
        array_map(fn (string $slug): Lesson => languageOf($other, $slug), ['one', 'two', 'three']);
    }
    languageOf($language, 'draft', ['status' => Lesson::STATUS_DRAFT, 'published_at' => null]);
    languageOf($language, 'gone', ['status' => Lesson::STATUS_WITHDRAWN]);

    foreach (['', '/one', '/one/present', '/draft', '/draft/present', '/gone', '/gone/present'] as $path) {
        $this->get("/{$language}/lessons{$path}")->assertNotFound();
    }

    foreach (['one', 'draft', 'gone'] as $slug) {
        $this->postJson("/{$language}/lessons/{$slug}/event", ['metric' => 'present'])->assertNotFound();
    }

    expect(array_unique(array_values(languageSection($language))))->toBe([false]);
    $this->actingAs(languageSubscriber());

    foreach (['one', 'draft', 'gone'] as $slug) {
        $this->postJson("/{$language}/lessons/{$slug}/rating", ['stars' => 5])->assertNotFound();
    }
})->with('lesson languages');

it('keeps one or two lessons reachable and out of every index', function (string $language, int $count): void {
    array_map(fn (string $slug): Lesson => languageOf($language, $slug), array_slice(['one', 'two'], 0, $count));

    expect(languageHtml("/{$language}/lessons"))->toContain('content="noindex, follow"')
        ->and(languageHtml("/{$language}/lessons/one"))->toContain('content="noindex, follow"')
        ->and(languageHtml("/{$language}/lessons/one/present"))->toContain('content="noindex, follow"')
        ->and(array_unique(array_values(languageSection($language))))->toBe([false]);

    $this->postJson("/{$language}/lessons/one/event", ['metric' => 'present'])->assertNoContent();
    $this->actingAs(languageSubscriber())->postJson("/{$language}/lessons/one/rating", ['stars' => 5])->assertOk();
    expect(array_unique(array_values(languageSection($language))))->toBe([false]);
})->with('lesson languages')->with([1, 2]);

it('opens the section with three lessons for a guest and for a person', function (string $language, bool $guest): void {
    array_map(fn (string $slug): Lesson => languageOf($language, $slug), ['one', 'two', 'three']);

    if (! $guest) {
        $this->actingAs(User::factory()->create(['email_verified_at' => now()]));
    }

    expect(languageHtml("/{$language}/lessons"))->not->toContain('noindex')
        ->and(languageHtml("/{$language}/lessons/one"))->not->toContain('noindex')
        ->and(languageHtml("/{$language}/lessons/one/present"))->toContain('noindex')
        ->and(array_unique(array_values(languageSection($language))))->toBe([true]);

    $this->postJson("/{$language}/lessons/one/event", ['metric' => 'present'])->assertNoContent();
    $this->actingAs(languageSubscriber())->postJson("/{$language}/lessons/one/rating", ['stars' => 5])->assertOk();
})->with('lesson languages')->with(['guest' => [true], 'person' => [false]]);

it('closes the section of one language when its third lesson is withdrawn and no other', function (): void {
    $editor = languageEditor();
    $lessons = [];

    foreach (['uz', 'en', 'ru', 'de', 'es'] as $language) {
        foreach (['one', 'two', 'three'] as $slug) {
            $lessons[$language][$slug] = languageOf($language, $slug);
        }
        expect(app(LessonCatalog::class)->opensSection($language))->toBeTrue();
    }

    app(LessonPublisher::class)->withdraw($lessons['de']['three'], $editor);

    expect(array_map(fn (string $language): int => app(LessonCatalog::class)->publishedCount($language), ['uz', 'en', 'ru', 'de', 'es']))->toBe([3, 3, 3, 2, 3])
        ->and(app(LessonCatalog::class)->openLanguages())->toEqualCanonicalizing(['uz', 'en', 'ru', 'es'])
        ->and(array_unique(array_values(languageSection('de'))))->toBe([false])
        ->and(array_unique(array_values(languageSection('en'))))->toBe([true])
        ->and(languageHtml('/de/lessons'))->toContain('content="noindex, follow"');
});

it('renews the sitemap when a lesson of another language changes', function (): void {
    foreach (['uz', 'es'] as $language) {
        array_map(fn (string $slug): Lesson => languageOf($language, $slug), ['one', 'two', 'three']);
    }
    $this->travelTo(now()->addDay()->startOfDay());
    languageHtml('/sitemap.xml');
    Lesson::query()->where('language', 'es')->where('slug', 'two')->sole()->update(['title' => 'Otra clase']);

    expect(languageHtml('/sitemap.xml'))->toContain('<loc>https://edugames.uz/es/lessons/two</loc><lastmod>'.now()->format('Y-m-d'));
});

it('shows the draft of a language to a content administrator only', function (string $language): void {
    languageOf($language, 'draft', ['status' => Lesson::STATUS_DRAFT, 'published_at' => null, ...($language === 'uz' ? ['document' => InventedLesson::document()] : [])]);
    $this->get("/{$language}/lessons/draft")->assertNotFound();
    $this->actingAs(languageEditor());

    expect(languageHtml("/{$language}/lessons/draft"))->toContain('noindex, nofollow')
        ->and(languageHtml("/{$language}/lessons/draft/present"))->toContain('noindex, nofollow');
})->with('lesson languages');

it('leads from every open lesson to an answer in each language', function (): void {
    $base = ListedLesson::create('asos');
    $key = ['counterpart' => $base->source];
    array_map(fn (string $slug): Lesson => ListedLesson::create($slug), ['ikki', 'uch']);

    foreach (['en', 'ru'] as $language) {
        languageOf($language, "twin-{$language}", $key);
        array_map(fn (string $slug): Lesson => languageOf($language, $slug, ['counterpart' => null]), ['two', 'three']);
    }
    languageOf('de', 'twin-de', $key);
    languageOf('es', 'twin-es', [...$key, 'status' => Lesson::STATUS_DRAFT]);

    expect(languageSwitch('/uz/lessons/asos'))->toEqualCanonicalizing(['uz' => '/uz/lessons/asos', 'en' => '/en/lessons/twin-en', 'ru' => '/ru/lessons/twin-ru', 'de' => '/de/lessons/twin-de', 'es' => '/es/games'])
        ->and(languageSwitch('/en/lessons/twin-en'))->toEqualCanonicalizing(['uz' => '/uz/lessons/asos', 'en' => '/en/lessons/twin-en', 'ru' => '/ru/lessons/twin-ru', 'de' => '/de/lessons/twin-de', 'es' => '/es/games'])
        ->and(languageSwitch('/en/lessons/two'))->toEqualCanonicalizing(['uz' => '/uz/lessons', 'en' => '/en/lessons/two', 'ru' => '/ru/lessons', 'de' => '/de/games', 'es' => '/es/games'])
        ->and(languageSwitch('/ru/lessons'))->toEqualCanonicalizing(['uz' => '/uz/lessons', 'en' => '/en/lessons', 'ru' => '/ru/lessons', 'de' => '/de/games', 'es' => '/es/games']);

    foreach (Lesson::query()->published()->get() as $lesson) {
        $switch = languageSwitch("/{$lesson->language}/lessons/{$lesson->slug}");
        expect(array_keys($switch))->toEqualCanonicalizing(Localization::enabledLocales());

        foreach ($switch as $path) {
            $this->get('https://edugames.uz'.$path)->assertOk();
        }
    }
});

it('names as alternates only pages that are indexed', function (): void {
    $base = ListedLesson::create('asos');
    array_map(fn (string $slug): Lesson => ListedLesson::create($slug), ['ikki', 'uch']);
    languageOf('en', 'twin-en', ['counterpart' => $base->source]);
    array_map(fn (string $slug): Lesson => languageOf('en', $slug, ['counterpart' => null]), ['two', 'three']);
    languageOf('de', 'twin-de', ['counterpart' => $base->source]);

    expect(languageAlternates('/uz/lessons'))->toEqualCanonicalizing(['uz' => '/uz/lessons', 'en' => '/en/lessons', 'x-default' => '/uz/lessons'])
        ->and(languageAlternates('/de/lessons'))->toBe([])
        ->and(languageAlternates('/uz/lessons?grade=3'))->toBe([])
        ->and(languageAlternates('/uz/lessons/asos'))->toEqualCanonicalizing(['uz' => '/uz/lessons/asos', 'en' => '/en/lessons/twin-en', 'x-default' => '/uz/lessons/asos'])
        ->and(languageAlternates('/en/lessons/twin-en'))->toEqualCanonicalizing(['uz' => '/uz/lessons/asos', 'en' => '/en/lessons/twin-en', 'x-default' => '/uz/lessons/asos'])
        ->and(languageAlternates('/de/lessons/twin-de'))->toBe([])
        ->and(languageAlternates('/en/lessons/two'))->toBe([]);
});

it('leads to lessons of the nearest grade when its own has too few', function (): void {
    $grades = ['first' => 1, 'second' => 2, 'third' => 3, 'fourth' => 4, 'other-fourth' => 4];
    $lessons = collect($grades)->map(fn (int $grade, string $slug): Lesson => languageOf('en', $slug, ['grade_id' => EducationGrade::query()->where('number', $grade)->sole()->getKey()]));
    languageOf('de', 'zweite', ['grade_id' => $lessons['second']->grade_id]);
    $near = fn (string $slug): array => array_column(app(LessonCatalog::class)->neighbours($lessons[$slug]), 'slug');

    expect($near('first'))->toBe(['second', 'third'])
        ->and($near('fourth'))->toBe(['other-fourth', 'third'])
        ->and($near('second'))->toHaveCount(2)->not->toContain('zweite', 'second');
});

it('finds the lessons of a language in the search of that language only', function (): void {
    foreach (['uz', 'en', 'ru', 'de', 'es'] as $language) {
        array_map(fn (string $slug): Lesson => languageOf($language, $slug, ['title' => "Zebra {$language} {$slug}"]), ['one', 'two', 'three']);
    }

    foreach (['uz', 'en', 'ru', 'de', 'es'] as $language) {
        $found = collect($this->getJson("/api/search?q=zebra&type=lessons&locale={$language}")->assertOk()->json('results'))->pluck('url');

        expect($found)->toHaveCount(3)
            ->and($found->every(fn (string $url): bool => str_contains($url, "/{$language}/lessons/")))->toBeTrue($language);
    }
});

it('offers a guest the price list, the sign-in and the registration and a person the price list alone', function (string $language): void {
    languageOf($language, 'one', $language === 'uz' ? ['document' => InventedLesson::document()] : []);
    $doors = function () use ($language): array {
        $html = (string) test()->get("/{$language}/lessons/one/present", ['Sec-Fetch-Site' => 'same-origin'])->assertOk()->getContent();
        preg_match('/<p class="ls-doors">(.*?)<\/p>/s', $html, $lock);
        preg_match_all('/<a class="(ls-go|ls-login)" href="([^"]+)">([^<]+)</', $lock[1] ?? '', $links, PREG_SET_ORDER);

        return array_map(fn (array $link): array => [$link[1], (string) parse_url($link[2], PHP_URL_PATH), $link[3]], $links);
    };
    $word = fn (string $key): string => e(__("lessons.present.lock.{$key}", locale: $language));
    $plan = ['ls-go', "/{$language}/pricing", $word('open')];

    expect($doors())->toBe([$plan, ['ls-login', "/{$language}/login", $word('login')], ['ls-login', "/{$language}/register", $word('register')]])
        ->and(session('url.intended'))->toEndWith("/{$language}/lessons/one/present");

    $this->actingAs(User::factory()->create(['email_verified_at' => now()]));
    expect($doors())->toBe([$plan]);

    $this->actingAs(languageSubscriber());
    expect($doors())->toBe([]);
})->with('lesson languages');

it('opens the set of the lesson in its language', function (string $language): void {
    $lesson = LanguageLesson::create($language, 'one');
    $owner = User::factory()->create(['id' => (int) config('edugames.official_sets.owner_id')]);
    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'subject_id' => $lesson->subject_id,
        'type' => GameContentService::SET_TYPE,
        'title' => 'Trial set',
        'slug' => 'trial-set',
        'language' => $language,
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'items_count' => 10,
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR, 'official_source' => sprintf(LanguageLesson::GAME, $language), 'grade_ids' => [$lesson->grade_id]],
    ]);
    $address = route('games.tug-of-war.play', ['locale' => $language, 'contentSet' => $set], false);
    $this->actingAs(languageSubscriber());

    expect((string) ($this->get("/{$language}/lessons/one")->assertOk()->viewData('game')['url'] ?? ''))->toEndWith($address)
        ->and(languageHtml("/{$language}/lessons/one/present"))->toContain($address);

    $set->update(['language' => 'uz']);

    expect($this->get("/{$language}/lessons/one")->assertOk()->viewData('game'))->toBeNull()
        ->and(languageHtml("/{$language}/lessons/one/present"))->not->toContain($address)->toContain("/{$language}/games/");
})->with(['en', 'ru', 'de', 'es']);

it('writes page, presenter and plan in the notation of the language', function (string $language, array $shown, string $foreign): void {
    LanguageLesson::create($language, 'one');
    $this->actingAs(languageSubscriber());
    $pages = array_map(fn (string $path): string => html_entity_decode(languageHtml("/{$language}/lessons/one{$path}")), ['page' => '', 'presenter' => '/present', 'plan' => '/present?print=plan']);

    foreach ($pages as $name => $html) {
        $html = preg_replace('/<head>.*?<\/head>|<(svg|style)\b.*?<\/\1>/s', '', $html);
        $own = Str::after($html, $name === 'page' ? 'lessons-slides' : '<body');
        $own = (string) preg_replace(['/\bdata-scene=("|\').*?\1/s', '/\b(?:href|src|class|id|style|x-[\w:.-]+|@[\w.-]+|data-scene-words)=("|\').*?\1/s'], '', $own);
        $own = str_replace("\u{A0}", ' ', strip_tags($own, ['img', 'button', 'section', 'li', 'figure', 'article']));

        foreach ($shown as $text) {
            expect($own)->toContain($text);
        }
        expect(preg_match($foreign, $own, $found))->toBe(0, "{$name}: ".($found[0] ?? ''));
    }
})->with([
    'en' => ['en', ['14 ÷ 4 = 3 R 2', '3 × 4 + 2 = 14', '3 × 5 = 15 cm²'], '/·|\d : \d|qold/u'],
    'ru' => ['ru', ['14 : 4 = 3 (ост. 2)', '4 · 3 + 2 = 14', '5 · 3 = 15 см²'], '/×|÷|qold|\d cm/u'],
    'de' => ['de', ['14 : 4 = 3 Rest 2', '3 · 4 + 2 = 14', '3 · 5 = 15 cm²'], '/×|÷|qold/u'],
    'es' => ['es', ['14 ÷ 4 = 3 (residuo 2)', '3 × 4 + 2 = 14', '3 × 5 = 15 cm²'], '/·|\d : \d|qold/u'],
]);

it('names the answers of a question with the letters of the language', function (string $language, string $first, string $second): void {
    LanguageLesson::create($language, 'one');
    $this->actingAs(languageSubscriber());

    expect(languageHtml("/{$language}/lessons/one/present"))->toContain("<i>{$first}</i>")->toContain("<i>{$second}</i>");
})->with([['en', 'A', 'B'], ['ru', 'А', 'Б']]);

it('keeps the capital of a German subject and lowers it elsewhere', function (string $language, string $title): void {
    languageOf($language, 'one');

    expect((string) $this->get("/{$language}/lessons/one")->assertOk()->viewData('title'))->toEndWith($title);
})->with([
    'de' => ['de', 'Mathematik'],
    'en' => ['en', 'mathematics'],
    'ru' => ['ru', 'математика'],
]);

it('writes the mean of the votes with the decimal mark of the language', function (string $language, string $mean): void {
    $lesson = languageOf($language, 'one');
    $people = User::factory()->count(6)->create();
    $people->each(fn (User $person, int $at) => app(LessonRatings::class)->store($person, $lesson, $at % 2 === 0 ? 5 : 4, null));

    expect(languageHtml("/{$language}/lessons/one"))->toContain(e(__('lessons.rating.average', ['average' => $mean, 'count' => 6], $language)));
})->with([['en', '4.5'], ['de', '4,5'], ['uz', '4,5']]);

it('leads an address without a language to Uzbek whatever else is published', function (): void {
    LanguageLesson::create('en', 'one');
    ListedLesson::create('bir');

    $this->get('/lessons/bir')->assertRedirectContains('/uz/lessons/bir');
    $this->get('/lessons')->assertRedirectContains('/uz/lessons');
});

it('names the language in the admin table and warns when that language closes', function (): void {
    $editor = languageEditor();
    $editor->givePermissionTo(config('admin.permissions.admin_access'));
    $this->actingAs($editor, 'admin');
    Filament::setCurrentPanel('admin');
    $english = array_map(fn (string $slug): Lesson => languageOf('en', $slug), ['one', 'two', 'three']);
    $uzbek = languageOf('uz', 'bir');

    Livewire::test(ListLessons::class)
        ->assertCanSeeTableRecords([...$english, $uzbek])
        ->filterTable('language', 'en')
        ->assertCanSeeTableRecords($english)
        ->assertCanNotSeeTableRecords([$uzbek])
        ->assertTableActionHasUrl('present', 'https://edugames.uz/en/lessons/one/present', $english[0])
        ->mountAction(TestAction::make('withdraw')->table($english[0]))
        ->assertMountedActionModalSee(__('admin.lessons.confirm.withdraw_closes_section'));

    Livewire::test(ListLessons::class)
        ->mountAction(TestAction::make('withdraw')->table($uzbek))
        ->assertMountedActionModalDontSee(__('admin.lessons.confirm.withdraw_closes_section'));

    expect(app(LessonCatalog::class)->atSectionMinimum('en'))->toBeTrue()
        ->and(app(LessonCatalog::class)->atSectionMinimum('uz'))->toBeFalse();
});

it('asks for the lessons of other languages once for a page', function (): void {
    $base = ListedLesson::create('asos');
    foreach (['en', 'ru', 'de', 'es'] as $language) {
        languageOf($language, 'twin', ['counterpart' => $base->source]);
    }
    $asked = 0;
    DB::listen(function ($query) use (&$asked): void {
        $asked += str_contains($query->sql, 'counterpart') && str_contains($query->sql, 'or ') ? 1 : 0;
    });
    languageHtml('/uz/lessons/asos');

    expect($asked)->toBe(1);
});
