<?php

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    Cache::flush();
});

const STANDARD_HUBS = [
    'tug-of-war' => GameContentService::GAME_TUG_OF_WAR,
    'baraban' => GameContentService::GAME_BARABAN,
    'jeopardy' => GameContentService::GAME_JEOPARDY,
    'tickets' => GameContentService::GAME_TICKETS,
    'match-pairs' => GameContentService::GAME_MATCH_PAIRS,
    'grouping' => GameContentService::GAME_GROUPING,
    'true-false' => GameContentService::GAME_TRUE_FALSE,
];

function publicHubSet(string $gameKey): ContentSet
{
    $set = GameSetFactory::create(User::factory()->create(), $gameKey);
    $set->forceFill(['visibility' => GameContentService::VISIBILITY_PUBLIC])->saveQuietly();
    Cache::flush();

    return $set;
}

it('renders every game hub with the shared header and one filled create button', function (string $slug): void {
    $html = $this->actingAs(User::factory()->create())
        ->get('/uz/games/'.$slug)
        ->assertOk()
        ->assertSee('dashboard-page-tile--back', false)
        ->assertSee('aria-label="'.e(__('games.back_to_games')).'"', false)
        ->assertDontSee('<ol class="flex min-w-0 items-center gap-1.5 text-xs', false)
        ->assertSee(__('games.create_set_action'))
        ->getContent();

    expect(substr_count($html, 'rounded-xl bg-brand-500 px-4 py-2.5'))->toBe(1)
        ->and($html)->toContain('dashboard-page-subtitle')
        ->and($html)->not->toContain('dashboard-page-heading--centered')
        ->and(substr_count($html, 'dashboard-page-tile--back'))->toBe(1);
})->with(array_keys(STANDARD_HUBS));

// The title, the rail and the create control are one header row (O-393): the rail
// sits between them, so the order inside that row is what has to hold.
it('puts the create control in the same row as the collection tabs', function (string $slug): void {
    $html = $this->actingAs(User::factory()->create())
        ->get('/uz/games/'.$slug)
        ->assertOk()
        ->getContent();

    $row = strpos($html, 'class="dashboard-header-bar"');
    $tablist = strpos($html, 'role="tablist"');
    $create = strpos($html, 'rounded-xl bg-brand-500 px-4 py-2.5');

    expect($row)->not->toBeFalse()
        ->and($tablist)->toBeGreaterThan($row)
        ->and($create)->toBeGreaterThan($tablist);
})->with(array_keys(STANDARD_HUBS));

it('keeps the create-form submit label separate from the hub create button', function (): void {
    expect(__('games.create_set'))->not->toBe(__('games.create_set_action'))
        ->and(__('games.create_set_action'))->toBe("To'plam yaratish");
});

it('shows no create button to a guest', function (): void {
    $this->get('/uz/games/tug-of-war')
        ->assertOk()
        ->assertDontSee(__('games.create_set_action'));
});

it('shows the verified badge beside a published set author', function (): void {
    $owner = User::factory()->create(['is_verified' => true, 'name' => 'Qobilbek | CEO']);
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'title' => 'Verified author set',
    ]);

    $this->get('/uz/games/tug-of-war')
        ->assertOk()
        ->assertSee($set->title)
        ->assertSee(asset('images/icons/verified.svg'), false);
});

it('links every guest card straight to the board instead of the login page', function (string $slug, string $gameKey): void {
    $set = publicHubSet($gameKey);

    $html = $this->get('/uz/games/'.$slug)->assertOk()->getContent();
    $card = Str::before(Str::after($html, route('games.'.$slug.'.play', ['locale' => 'uz', 'contentSet' => $set])), '</article>');

    expect($html)->toContain(route('games.'.$slug.'.play', ['locale' => 'uz', 'contentSet' => $set]))
        ->and(Str::before(Str::after($html, 'id="hub-panel-public"'), '</article>'))->not->toContain('/uz/login')
        ->and($card)->not->toContain(e(__('auth.sign_in')));
})->with(fn (): array => collect(STANDARD_HUBS)->map(fn (string $key, string $slug): array => [$slug, $key])->values()->all());

it('lets a guest open a public native jeopardy or tickets set and refuses a private one', function (string $slug, string $gameKey): void {
    $this->seed(EducationSeeder::class);
    $public = publicHubSet($gameKey);
    $private = GameSetFactory::create(User::factory()->create(), $gameKey);
    auth()->logout();

    $this->get('/uz/games/'.$slug.'/'.$public->uuid)->assertOk();
    $this->get('/uz/games/'.$slug.'/'.$private->uuid)->assertNotFound();
})->with([
    ['jeopardy', GameContentService::GAME_JEOPARDY],
    ['tickets', GameContentService::GAME_TICKETS],
]);

it('wires the tabs to their panels for keyboard and screen reader use', function (): void {
    $html = $this->actingAs(User::factory()->create())->get('/uz/games/tickets')->assertOk()->getContent();

    expect($html)
        ->toContain('id="hub-panel-tab-public"')
        ->toContain('aria-controls="hub-panel-public"')
        ->toContain('aria-labelledby="hub-panel-tab-public"')
        ->toContain('aria-labelledby="hub-panel-tab-me"')
        ->toContain('x-on:keydown="window.edugamesTabKeydown($event)"')
        ->toContain('role="combobox"')
        ->toContain('role="listbox"');
});

it('keeps the apply button disabled until the selection changes', function (): void {
    $html = $this->get('/uz/games/tug-of-war')->assertOk()->getContent();

    expect($html)
        ->toContain('data-game-hub-filter')
        ->toContain(':disabled="!isDirty()"')
        ->toContain("canClear() ? 'inline-flex' : 'max-lg:hidden lg:inline-flex lg:invisible'")
        ->toContain('hasApplied: false')
        ->and(preg_match('/<button\b(?=[^>]*\bdata-hub-reset\b)[^>]*\sclass="([^"]*)"/', $html, $reset))->toBe(1)
        ->and(array_intersect(explode(' ', $reset[1]), ['flex', 'block', 'inline-block', 'grid', 'contents', 'inline-flex', 'inline']))->toBe([])
        ->and($reset[1])->toContain('max-lg:hidden lg:inline-flex lg:invisible')
        ->and(preg_match('/<button\b(?=[^>]*\bdata-hub-reset\b)[^>]*\sdisabled[\s>=]/', $html))->toBe(1);
});

it('builds chip links without the tab, dropping the subject with the grade and every page', function (): void {
    $this->seed(EducationSeeder::class);
    $grade = (int) EducationGrade::query()->orderBy('id')->value('id');

    $subject = (string) collect(app(\App\Http\Controllers\GameHubController::class)->tugOfWarHub(request())->getData()['subjectCatalog'] ?? [])
        ->first(fn (array $option): bool => in_array($grade, $option['grade_ids'] ?? [], true))['id'];

    // The active paginator stays in range so the page is served; the sibling page number is
    // what the chips must still drop (a page past the end now redirects).
    $html = $this->get('/uz/games/tug-of-war?tab=public&grade='.$grade.'&subject='.$subject.'&language=en&public_page=1&me_page=3')
        ->assertOk()
        ->getContent();

    $chipList = Str::before(Str::after($html, 'aria-label="'.e(__('games.applied_filters_label')).'"'), '</ul>');
    preg_match_all('/<a\s+href="([^"]+)"\s+:href="tabUrl\(/', $chipList, $matches);
    $chipUrls = array_map('html_entity_decode', $matches[1]);

    expect($chipUrls)->toHaveCount(3)
        ->and($chipUrls[0])->toContain('language=en')->not->toContain('grade=')->not->toContain('subject=')
        ->and($chipUrls[1])->toContain('grade='.$grade)->toContain('language=en')->not->toContain('subject=')
        ->and($chipUrls[2])->toContain('grade='.$grade)->toContain('subject='.$subject)->not->toContain('language=')
        ->and(implode(' ', $chipUrls))->not->toContain('tab=')->not->toContain('_page=');

    $arrays = $this->get('/uz/games/tug-of-war?grade[]=1&subject[]=x&language[]=uz')->assertOk()->getContent();

    expect($arrays)->not->toContain('aria-label="'.e(__('games.applied_filters_label')).'"')
        ->and(Str::before(Str::after($arrays, 'data-game-hub-filter'), '</form>'))->not->toContain('%5B');
});

it('names the applied filters under the closed button of a phone', function (string $locale): void {
    $this->seed(EducationSeeder::class);
    $grade = (int) EducationGrade::query()->orderBy('id')->value('id');
    $subject = (int) EducationSubject::query()->orderBy('id')->value('id');
    app()->setLocale($locale);
    $url = '/'.$locale.'/games/tug-of-war';
    $rowOf = fn (string $html): string => Str::before(Str::after($html, 'data-hub-filters-applied'), '<form');
    $linksOf = function (string $html): array {
        preg_match_all('/<a\s+href="([^"]+)"\s+:href="tabUrl\(/', $html, $links);

        return array_map(fn (string $link): string => (string) parse_url(html_entity_decode($link), PHP_URL_QUERY), $links[1]);
    };

    $plain = $this->get($url)->assertOk()->getContent();
    expect($plain)->not->toContain('data-hub-filters-applied')->not->toContain('data-hub-filters-count');

    $one = $this->get($url.'?language=en')->assertOk()->getContent();
    expect(preg_match('/data-hub-filters-count[^>]*>1</', $one))->toBe(1)
        ->and($linksOf($rowOf($one)))->toBe([''])
        ->and($rowOf($one))->toContain('English')->not->toContain(__('games.reset_filters'));

    $all = $this->get($url.'?grade='.$grade.'&subject='.$subject.'&language=en')->assertOk()->getContent();
    expect(preg_match('/data-hub-filters-count[^>]*>3</', $all))->toBe(1)
        ->and($linksOf($rowOf($all)))->toBe(['language=en', 'grade='.$grade.'&language=en', 'grade='.$grade.'&subject='.$subject, ''])
        ->and($rowOf($all))->toContain('aria-label="'.e(__('games.applied_filters_label')).'"')
        ->toContain(e(__('games.reset_filters')))
        ->and(substr_count($all, 'aria-label="'.e(__('games.applied_filters_label')).'"'))->toBe(2);
})->with(['uz', 'en', 'ru', 'de', 'es']);

it('never hands a hub a subject without a grade', function (string $slug): void {
    $this->seed(EducationSeeder::class);
    $subject = EducationSubject::query()->firstOrFail();
    $html = $this->get('/uz/games/'.$slug.'?subject='.$subject->getKey())->assertOk()->getContent();

    expect($html)->toContain('gameHubFilter({')
        ->toContain("subject: '',")
        ->not->toContain('waitingSubject');
})->with(array_keys(STANDARD_HUBS));

it('keeps the filters on hub page links without the public tab or the sibling page', function (): void {
    config(['games.hub_per_page' => 1]);
    publicHubSet(GameContentService::GAME_TICKETS);
    publicHubSet(GameContentService::GAME_TICKETS);

    $response = $this->get('/uz/games/tickets?language=uz&me_page=4&utm=x')->assertOk();
    $next = urldecode((string) $response->viewData('publicSets')->url(2));

    expect($next)->not->toContain('tab=')
        ->toContain('language=uz')
        ->toContain('public_page=2')
        ->not->toContain('me_page')
        ->not->toContain('utm=');
});

it('lists every quiz subject the user owns under my sets', function (): void {
    $owner = User::factory()->create();
    $other = User::factory()->create();

    foreach ([[$owner, 'Mine public', 'public'], [$owner, 'Mine private', 'private'], [$other, 'Theirs public', 'public']] as [$user, $name, $visibility]) {
        OnlineQuizSubject::query()->create(['user_id' => $user->getKey(), 'name' => $name, 'slug' => Str::slug($name), 'language' => 'uz', 'visibility' => $visibility]);
    }

    $html = $this->actingAs($owner)->get('/uz/games/online-quiz')->assertOk()->getContent();
    $minePanel = Str::after($html, 'id="online-quiz-panel-private"');

    expect($minePanel)->toContain('Mine public')
        ->toContain('Mine private')
        ->not->toContain('Theirs public')
        ->toContain("activeTab: 'me'")
        ->and(Str::before(Str::after($html, 'role="tablist"'), '</div>'))
        ->toContain(e(__('games.my_sets')))
        ->not->toContain(e(__('games.private_label')));
});

it('gives the quiz the shared header with its own create link and secondary actions', function (): void {
    $html = $this->actingAs(User::factory()->create())->get('/uz/games/online-quiz')->assertOk()->getContent();

    expect(substr_count($html, 'rounded-xl bg-brand-500 px-4 py-2.5'))->toBe(1)
        ->and($html)->toContain(route('games.online-quiz.subjects.create', ['locale' => 'uz']))
        ->not->toContain('/games/create?game=')
        // O-397: the bare session page returns a signed-in host here, so the link
        // that opened it is gone and only the join page is offered.
        ->not->toContain(e(__('online-quiz.manage.open_session_page')))
        ->toContain(e(__('online-quiz.manage.open_join_page')));
});

it('keeps visibility and filters on quiz page links without the sibling page', function (): void {
    $owner = User::factory()->create();

    foreach (range(1, 30) as $index) {
        OnlineQuizSubject::query()->create(['user_id' => $owner->getKey(), 'name' => 'Quiz '.$index, 'slug' => 'quiz-'.$index, 'language' => 'uz', 'visibility' => 'private']);
    }

    $response = $this->actingAs($owner)->get('/uz/games/online-quiz?visibility=private&language=uz&q=Quiz&public_page=2')->assertOk();
    $next = urldecode((string) $response->viewData('privateSubjects')->url(2));

    expect($next)->toContain('visibility=private')
        ->toContain('language=uz')
        ->toContain('q=Quiz')
        ->toContain('private_page=2')
        ->not->toContain('public_page');
});

it('leaves my games and pricing on their own tab behaviour', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)->get('/uz/my-games')
        ->assertOk()
        ->assertSee(__('games.new_set'))
        ->assertDontSee('onTabKeydown', false);
});

function quizSubjectFor(User $owner, string $name, array $attributes = []): OnlineQuizSubject
{
    return OnlineQuizSubject::query()->create([
        'user_id' => $owner->getKey(),
        'name' => $name,
        'slug' => Str::slug($name),
        'language' => 'uz',
        'visibility' => 'public',
        ...$attributes,
    ]);
}

it('facets quiz subjects by grade, including extra grades and the other subject', function (): void {
    $this->seed(EducationSeeder::class);
    $owner = User::factory()->create();
    [$first, $second] = EducationGrade::query()->orderBy('id')->limit(2)->pluck('id')->all();
    $subjectId = (int) \App\Models\EducationSubject::query()->value('id');

    quizSubjectFor($owner, 'Faceted', ['grade_id' => $first, 'subject_id' => $subjectId, 'config' => ['grade_ids' => [$first, $second]]]);
    quizSubjectFor($owner, 'Other topic', ['grade_id' => $first, 'config' => ['subject_selection' => 'other']]);

    $availability = $this->actingAs($owner)->get('/uz/games/online-quiz')->assertOk()->viewData('subjectAvailability');

    expect($availability[$first])->toContain($subjectId)->toContain('other')
        ->and($availability[$second])->toContain($subjectId);
});

it('filters quiz subjects by an extra grade and ignores a subject without a grade', function (): void {
    $this->seed(EducationSeeder::class);
    $owner = User::factory()->create();
    [$first, $second] = EducationGrade::query()->orderBy('id')->limit(2)->pluck('id')->all();
    $subjects = \App\Models\EducationSubject::query()->limit(2)->pluck('id')->all();

    quizSubjectFor($owner, 'Two grades', ['grade_id' => $first, 'subject_id' => $subjects[0], 'config' => ['grade_ids' => [$first, $second]]]);
    quizSubjectFor($owner, 'Other subject', ['grade_id' => $first, 'subject_id' => $subjects[1]]);

    $this->actingAs($owner)->get('/uz/games/online-quiz?grade='.$second)
        ->assertOk()
        ->assertSee('Two grades')
        ->assertDontSee('Other subject');

    $this->actingAs($owner)->get('/uz/games/online-quiz?subject='.$subjects[0])
        ->assertOk()
        ->assertSee('Two grades')
        ->assertSee('Other subject')
        ->assertDontSee(e(__('games.remove_filter', ['filter' => ''])), false);
});

it('drops an unknown quiz language instead of echoing it as a filter', function (): void {
    $owner = User::factory()->create();

    $response = $this->actingAs($owner)->get('/uz/games/online-quiz?language=ANY%20TEXT&status=weird')->assertOk();

    expect($response->viewData('selectedLanguage'))->toBe('')
        ->and($response->viewData('selectedStatus'))->toBe('')
        ->and($response->getContent())->not->toContain('ANY TEXT');
});

it('offers a guest only the public tab, even from a my-sets link', function (): void {
    $html = $this->get('/uz/games/tickets?tab=me')->assertOk()->getContent();

    expect($html)->not->toContain('id="hub-panel-tab-me"')
        ->and(Str::before(Str::after($html, 'tabs: '), ','))->not->toContain('me');
});

it('names the page in the title of a later hub page and leaves page one alone', function (string $locale): void {
    config(['games.hub_per_page' => 1]);
    publicHubSet(GameContentService::GAME_TUG_OF_WAR);
    publicHubSet(GameContentService::GAME_TUG_OF_WAR);
    auth()->logout();

    $titles = function (string $path) use ($locale): array {
        $html = (string) $this->get('/'.$locale.$path)->assertOk()->getContent();
        preg_match('/<title>([^<]*)<\/title>/', $html, $title);
        preg_match('/<meta property="og:title" content="([^"]*)">/', $html, $og);
        preg_match('/<meta name="twitter:title" content="([^"]*)">/', $html, $twitter);

        return array_map(fn (string $value): string => html_entity_decode($value, ENT_QUOTES), [$title[1], $og[1], $twitter[1]]);
    };

    $first = (string) trans('seo.pages.games_tug-of-war_hub.title', [], $locale);
    $second = Str::beforeLast($first, ' - EduGames.uz').' — '.trans('pagination.page', ['page' => 2], $locale).' - EduGames.uz';

    expect($first)->toEndWith(' - EduGames.uz')
        ->and($titles('/games/tug-of-war'))->toBe([$first, $first, $first])
        ->and($titles('/games/tug-of-war?public_page=2'))->toBe([$second, $second, $second]);
})->with(['uz', 'ru', 'en', 'de', 'es']);
