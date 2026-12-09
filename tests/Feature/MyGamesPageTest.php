<?php

use App\Models\ContentSet;
use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Redis;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    Redis::shouldReceive('hMget')->andThrow(new RuntimeException('pending counters unavailable'))->byDefault();
    $this->owner = User::factory()->create();
});

function myGameSet(User $owner, string $title, string $gameKey = GameContentService::GAME_TUG_OF_WAR, string $visibility = 'private', string $updatedAt = '2026-10-10 10:00:00', ?string $createdAt = null, int $playsCount = 0, bool $nullCreatedAt = false): ContentSet
{
    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => $title,
        'type' => GameContentService::SET_TYPE,
        'visibility' => $visibility,
        'status' => 'published',
        'language' => 'uz',
        'items_count' => 5,
        'config' => ['game_key' => $gameKey],
    ]);

    $set->forceFill([
        'updated_at' => $updatedAt,
        'created_at' => $nullCreatedAt ? null : ($createdAt ?? $updatedAt),
        'plays_count' => $playsCount,
    ])->saveQuietly();

    return $set;
}

function myQuizSubject(User $owner, string $name, ?string $updatedAt = null, ?string $createdAt = null): OnlineQuizSubject
{
    $subject = OnlineQuizSubject::query()->create([
        'user_id' => $owner->getKey(),
        'name' => $name,
        'slug' => Str::slug($name).'-'.Str::random(4),
        'language' => 'uz',
        'visibility' => 'private',
    ]);

    if ($updatedAt !== null || $createdAt !== null) {
        $subject->forceFill([
            'updated_at' => $updatedAt ?? $subject->updated_at,
            'created_at' => $createdAt ?? $updatedAt ?? $subject->created_at,
        ])->saveQuietly();
    }

    return $subject;
}

/**
 * @return list<string>
 */
function myGamesTitles(mixed $paginator): array
{
    return collect($paginator->items())->pluck('title')->all();
}

it('sends a guest to the sign-in page', function (): void {
    $this->get('/uz/my-games')->assertRedirect();
});

it('lists every set the user owns across games, newest edit first, and nobody else\'s', function (): void {
    $other = User::factory()->create();
    myGameSet($this->owner, 'Old tug', GameContentService::GAME_TUG_OF_WAR, 'public', '2026-10-01 10:00:00');
    myGameSet($this->owner, 'Baraban set', 'baraban', 'private', '2026-10-05 10:00:00');
    myGameSet($this->owner, 'Jeopardy set', 'jeopardy', 'public', '2026-10-12 10:00:00');
    myGameSet($other, 'Foreign set', GameContentService::GAME_TUG_OF_WAR, 'public', '2026-10-13 10:00:00');
    myGameSet($this->owner, 'Deleted set', 'tickets', 'private', '2026-10-13 11:00:00')->delete();

    $response = $this->actingAs($this->owner)->get('/uz/my-games')->assertOk();

    expect(myGamesTitles($response->viewData('sets')))->toBe(['Jeopardy set', 'Baraban set', 'Old tug']);

    $response
        ->assertSee(__('games.tug_of_war_hub_title'))
        ->assertSee(__('baraban.catalog_title'))
        ->assertSee(__('jeopardy.hub_title'))
        ->assertDontSee('Foreign set')
        ->assertDontSee('Deleted set');
});

it('shows verified authors on owned game and online quiz cards', function (): void {
    $this->owner->forceFill(['is_verified' => true])->saveQuietly();
    myGameSet($this->owner, 'Verified game');
    myQuizSubject($this->owner, 'Verified quiz');

    $this->actingAs($this->owner)
        ->get('/uz/my-games?tab=sets')
        ->assertOk()
        ->assertSee(asset('images/icons/verified.svg'), false)
        ->assertSee('Verified game');

    $this->actingAs($this->owner)
        ->get('/uz/my-games?tab=quiz')
        ->assertOk()
        ->assertSee(asset('images/icons/verified.svg'), false)
        ->assertSee('Verified quiz');
});

it('links each card to the play route of its own game', function (): void {
    $set = myGameSet($this->owner, 'Pairs', 'match_pairs');

    $this->actingAs($this->owner)->get('/uz/my-games')
        ->assertOk()
        ->assertSee(route('games.match-pairs.play', ['locale' => 'uz', 'contentSet' => $set]), false);
});

it('filters by game type, visibility and a literal title search', function (): void {
    myGameSet($this->owner, 'Tug public', GameContentService::GAME_TUG_OF_WAR, 'public');
    myGameSet($this->owner, 'Tug private', GameContentService::GAME_TUG_OF_WAR, 'private');
    myGameSet($this->owner, 'Baraban public', 'baraban', 'public');
    myGameSet($this->owner, '100% fractions', 'baraban', 'private');

    $titles = fn (string $query): array => myGamesTitles($this->actingAs($this->owner)->get('/uz/my-games?'.$query)->assertOk()->viewData('sets'));

    expect($titles('game=tug_of_war'))->toEqualCanonicalizing(['Tug public', 'Tug private'])
        ->and($titles('visibility=public'))->toEqualCanonicalizing(['Tug public', 'Baraban public'])
        ->and($titles('game=baraban&visibility=public'))->toBe(['Baraban public'])
        ->and($titles('q=100%25'))->toBe(['100% fractions'])
        ->and($titles('q=%25'))->toBe(['100% fractions'])
        ->and($titles('game=unknown'))->toHaveCount(4);
});

it('pages by the hub page size and keeps the filters and tab in the links', function (): void {
    config(['games.hub_per_page' => 2]);

    foreach (range(1, 3) as $index) {
        myGameSet($this->owner, 'Set '.$index, 'baraban', 'private', '2026-10-0'.$index.' 10:00:00');
    }

    $sets = $this->actingAs($this->owner)->get('/uz/my-games?game=baraban')->assertOk()->viewData('sets');

    expect($sets->count())->toBe(2)
        ->and($sets->url(2))->toContain('game=baraban')->toContain('tab=sets')->toEndWith('#hub-panel-sets');
});

it('shows the online quiz tab only to a user who owns a quiz subject', function (): void {
    myGameSet($this->owner, 'Some set');

    $this->actingAs($this->owner)->get('/uz/my-games')
        ->assertOk()
        ->assertDontSee('id="hub-panel-quiz"', false);

    myQuizSubject(User::factory()->create(), 'Foreign quiz');
    myQuizSubject($this->owner, 'My quiz');

    $response = $this->actingAs($this->owner)->get('/uz/my-games?tab=quiz')->assertOk();

    expect($response->viewData('currentTab'))->toBe('quiz');
    $response->assertSee('id="hub-panel-quiz"', false)
        ->assertSee('My quiz')
        ->assertDontSee('Foreign quiz');
});

it('shows an empty state with a create link for a user with no games', function (): void {
    $this->actingAs($this->owner)->get('/uz/my-games')
        ->assertOk()
        ->assertSee(__('games.my_games.empty_title'))
        ->assertSee(Illuminate\Support\Str::after(url('/uz/games/create'), url('/')), false);
});

it('keeps the query count independent of the number of cards', function (): void {
    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->owner)->get('/uz/my-games')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    myGameSet($this->owner, 'One', 'baraban');
    $one = $count();

    foreach (range(2, 8) as $index) {
        myGameSet($this->owner, 'Set '.$index, $index % 2 === 0 ? 'jeopardy' : 'tickets');
    }

    expect($count())->toBeLessThanOrEqual($one + 2);
});

it('answers array-shaped query parameters with the unfiltered page instead of an error', function (): void {
    myGameSet($this->owner, 'Still listed');

    $sets = $this->actingAs($this->owner)
        ->get('/uz/my-games?q[]=x&game[]=baraban&visibility[]=public&tab[]=quiz')
        ->assertOk()
        ->viewData('sets');

    expect(myGamesTitles($sets))->toBe(['Still listed']);
});

it('keeps other users\' sets out of every filter, including legacy sets with no game key', function (): void {
    $other = User::factory()->create();
    myGameSet($this->owner, 'Mine', GameContentService::GAME_TUG_OF_WAR, 'public');

    foreach (['public', 'private'] as $visibility) {
        $legacy = myGameSet($other, 'Foreign legacy '.$visibility, GameContentService::GAME_TUG_OF_WAR, $visibility);
        $legacy->forceFill(['config' => ['grade_ids' => []]])->saveQuietly();
    }

    foreach (['game=tug_of_war', 'game=tug_of_war&visibility=public', 'game=tug_of_war&visibility=private', 'q=Foreign'] as $query) {
        $titles = myGamesTitles($this->actingAs($this->owner)->get('/uz/my-games?'.$query)->assertOk()->viewData('sets'));

        expect($titles)->not->toContain('Foreign legacy public')->not->toContain('Foreign legacy private');
    }

    expect(myGamesTitles($this->actingAs($this->owner)->get('/uz/my-games?game=tug_of_war')->viewData('sets')))->toBe(['Mine']);
});

it('opens on the online quiz tab for a user who owns quizzes but no sets', function (): void {
    myQuizSubject($this->owner, 'Only quiz');

    expect($this->actingAs($this->owner)->get('/uz/my-games')->assertOk()->viewData('currentTab'))->toBe('quiz')
        ->and($this->actingAs($this->owner)->get('/uz/my-games?tab=sets')->viewData('currentTab'))->toBe('sets');
});

it('offers a create link for every game type and for online quizzes', function (): void {
    $response = $this->actingAs($this->owner)->get('/uz/my-games')->assertOk();

    foreach (['tug-of-war', 'baraban', 'match-pairs', 'grouping', 'jeopardy', 'tickets', 'true-false'] as $game) {
        $response->assertSee(route('games.create', ['locale' => 'uz', 'game' => $game]), false);
    }

    $response->assertSee(route('games.online-quiz.subjects.create', ['locale' => 'uz']), false);
});

it('returns to My games, filters included, after deleting a set from it', function (): void {
    $set = myGameSet($this->owner, 'To delete', 'baraban', 'public');
    $from = route('games.mine', ['locale' => 'uz', 'game' => 'baraban']);

    $this->actingAs($this->owner)
        ->from($from)
        ->delete(route('games.destroy', ['locale' => 'uz', 'contentSet' => $set]))
        ->assertRedirect($from);
});

it('still returns to the hub after deleting a set from anywhere else', function (): void {
    $set = myGameSet($this->owner, 'To delete', 'baraban', 'public');

    $this->actingAs($this->owner)
        ->from(route('games.baraban.hub', ['locale' => 'uz']))
        ->delete(route('games.destroy', ['locale' => 'uz', 'contentSet' => $set]))
        ->assertRedirect(route('games.baraban.hub', ['locale' => 'uz', 'tab' => 'public']));
});

it('sends a page past the end back to the last page instead of an empty list', function (): void {
    config(['games.hub_per_page' => 2]);
    myGameSet($this->owner, 'Only set', 'baraban');

    $this->actingAs($this->owner)
        ->get('/uz/my-games?game=baraban&page=3')
        ->assertRedirect(route('games.mine', ['locale' => 'uz', 'game' => 'baraban', 'tab' => 'sets', 'page' => 1]).'#hub-panel-sets');
});

it('rebuilds the post-delete My games url from allowed parameters only', function (): void {
    $set = myGameSet($this->owner, 'To delete', 'baraban', 'public');

    $this->actingAs($this->owner)
        ->from('https://evil.example\\@localhost/uz/my-games?game=baraban&next=https://evil.example&q[]=x')
        ->delete(route('games.destroy', ['locale' => 'uz', 'contentSet' => $set]))
        ->assertRedirect(route('games.mine', ['locale' => 'uz', 'game' => 'baraban']));
});

it('sends a quiz page past the end back to the last quiz page', function (): void {
    config(['games.hub_per_page' => 2]);
    myQuizSubject($this->owner, 'Only quiz');

    $this->actingAs($this->owner)
        ->get('/uz/my-games?tab=quiz&quiz_page=4')
        ->assertRedirect(route('games.mine', ['locale' => 'uz', 'tab' => 'quiz', 'quiz_page' => 1]).'#hub-panel-quiz');
});

it('keeps the tab the user is on when a stale page of the other tab is clamped', function (): void {
    config(['games.hub_per_page' => 2]);
    myGameSet($this->owner, 'A set');
    myQuizSubject($this->owner, 'A quiz');

    $this->actingAs($this->owner)
        ->get('/uz/my-games?tab=sets&quiz_page=3')
        ->assertRedirect(route('games.mine', ['locale' => 'uz', 'tab' => 'sets', 'quiz_page' => 1]).'#hub-panel-sets');
});

it('orders by the creation date, not the edit date, under sort=newest', function (): void {
    myGameSet($this->owner, 'Edited today, made first', updatedAt: '2026-11-20 10:00:00', createdAt: '2026-01-01 10:00:00');
    myGameSet($this->owner, 'Never edited, made last', updatedAt: '2026-02-01 10:00:00', createdAt: '2026-06-01 10:00:00');

    $titles = $this->actingAs($this->owner)
        ->get('/uz/my-games?sort=newest')
        ->assertOk()
        ->viewData('sets')
        ->pluck('title')
        ->all();

    expect($titles)->toBe(['Never edited, made last', 'Edited today, made first']);
});

it('puts a set with no creation date last under both creation orderings', function (): void {
    myGameSet($this->owner, 'Oldest dated', updatedAt: '2026-11-01 10:00:00', createdAt: '2026-01-01 10:00:00');
    myGameSet($this->owner, 'Newest dated', updatedAt: '2026-02-01 10:00:00', createdAt: '2026-06-01 10:00:00');
    myGameSet($this->owner, 'Undated', updatedAt: '2026-03-01 10:00:00', nullCreatedAt: true);

    $oldest = $this->actingAs($this->owner)
        ->get('/uz/my-games?sort=oldest')
        ->assertOk()
        ->viewData('sets')
        ->pluck('title')
        ->all();

    $newest = $this->actingAs($this->owner)
        ->get('/uz/my-games?sort=newest')
        ->assertOk()
        ->viewData('sets')
        ->pluck('title')
        ->all();

    expect($oldest)->toBe(['Oldest dated', 'Newest dated', 'Undated']);
    expect($newest)->toBe(['Newest dated', 'Oldest dated', 'Undated']);
});

it('orders by the stored play counter under sort=popular', function (): void {
    myGameSet($this->owner, 'Played most', updatedAt: '2026-01-01 10:00:00', createdAt: '2026-01-01 10:00:00', playsCount: 90);
    myGameSet($this->owner, 'Played least', updatedAt: '2026-11-20 10:00:00', createdAt: '2026-11-20 10:00:00', playsCount: 3);

    $titles = $this->actingAs($this->owner)
        ->get('/uz/my-games?sort=popular')
        ->assertOk()
        ->viewData('sets')
        ->pluck('title')
        ->all();

    expect($titles)->toBe(['Played most', 'Played least']);
});

it('keeps the popular page query count independent of the number of cards', function (): void {
    Redis::shouldReceive('hMget')->andReturn([null]);

    $count = function (): int {
        DB::flushQueryLog();
        DB::enableQueryLog();
        $this->actingAs($this->owner)->get('/uz/my-games?sort=popular')->assertOk();
        DB::disableQueryLog();

        return count(DB::getQueryLog());
    };

    myGameSet($this->owner, 'One', playsCount: 1);
    $one = $count();

    foreach (range(2, 12) as $index) {
        myGameSet($this->owner, 'Set '.$index, playsCount: $index);
    }

    expect($count())->toBeLessThanOrEqual($one + 2);
});

it('lets plays recorded today overtake a stored leader under sort=popular', function (): void {
    $leader = myGameSet($this->owner, 'Stored leader', updatedAt: '2026-01-02 10:00:00', createdAt: '2026-01-02 10:00:00', playsCount: 10);
    $surging = myGameSet($this->owner, 'Played today', updatedAt: '2026-01-01 10:00:00', createdAt: '2026-01-01 10:00:00', playsCount: 0);

    Redis::shouldReceive('hMget')->andReturnUsing(function (string $key, array $fields) use ($surging): array {
        return array_map(fn (string $field): ?string => str_contains($field, (string) $surging->getKey()) ? '25' : null, $fields);
    });

    $sets = $this->actingAs($this->owner)
        ->get('/uz/my-games?sort=popular')
        ->assertOk()
        ->viewData('sets');

    expect($sets->pluck('title')->all())->toBe(['Played today', 'Stored leader']);
    expect((int) $sets->firstWhere('id', $surging->id)->display_plays_count)->toBe(50);
    expect((int) $sets->firstWhere('id', $leader->id)->display_plays_count)->toBe(10);
});

it('pages the popular ordering from the merged order, not the stored column', function (): void {
    config(['games.hub_per_page' => 2]);
    $a = myGameSet($this->owner, 'Stored 30', playsCount: 30);
    $b = myGameSet($this->owner, 'Stored 20', playsCount: 20);
    $c = myGameSet($this->owner, 'Stored 0 played today', playsCount: 0);
    myGameSet($this->owner, 'Stored 5', playsCount: 5);

    Redis::shouldReceive('hMget')->andReturnUsing(function (string $key, array $fields) use ($c): array {
        return array_map(fn (string $field): ?string => str_contains($field, (string) $c->getKey()) ? '40' : null, $fields);
    });

    $page = $this->actingAs($this->owner)->get('/uz/my-games?sort=popular')->assertOk()->viewData('sets');
    expect($page->pluck('title')->all())->toBe(['Stored 0 played today', 'Stored 30']);
    expect($page->total())->toBe(4);
    expect($page->lastPage())->toBe(2);

    $second = $this->actingAs($this->owner)->get('/uz/my-games?sort=popular&page=2')->assertOk()->viewData('sets');
    expect($second->pluck('title')->all())->toBe(['Stored 20', 'Stored 5']);
    expect($second->pluck('id')->all())->not->toContain($a->id);
    expect($second->pluck('id')->all())->not->toContain($c->id);
});

it('falls back to the default ordering for an unusable sort value', function (string $query): void {
    myGameSet($this->owner, 'Edited last', updatedAt: '2026-11-20 10:00:00', createdAt: '2026-01-01 10:00:00');
    myGameSet($this->owner, 'Edited first', updatedAt: '2026-02-01 10:00:00', createdAt: '2026-06-01 10:00:00');

    $response = $this->actingAs($this->owner)->get('/uz/my-games?'.$query)->assertOk();

    expect($response->viewData('sets')->pluck('title')->all())->toBe(['Edited last', 'Edited first']);
    expect($response->viewData('sort'))->toBe('recent');
})->with([
    'unknown word' => ['sort=nonsense'],
    'empty value' => ['sort='],
    'padded empty value' => ['sort=%20%20'],
    'quiz-only value on the sets panel' => ['sort=title'],
    'most played asked of the quiz panel' => ['quiz_sort=popular&sort=bogus'],
]);

it('accepts a sort value wrapped in whitespace', function (): void {
    myGameSet($this->owner, 'Made first', updatedAt: '2026-11-20 10:00:00', createdAt: '2026-01-01 10:00:00');
    myGameSet($this->owner, 'Made last', updatedAt: '2026-02-01 10:00:00', createdAt: '2026-06-01 10:00:00');

    $response = $this->actingAs($this->owner)->get('/uz/my-games?sort=%20newest%20')->assertOk();

    expect($response->viewData('sort'))->toBe('newest');
    expect($response->viewData('sets')->pluck('title')->all())->toBe(['Made last', 'Made first']);
});

it('accepts a sort value in any case', function (): void {
    myGameSet($this->owner, 'Made first', updatedAt: '2026-11-20 10:00:00', createdAt: '2026-01-01 10:00:00');
    myGameSet($this->owner, 'Made last', updatedAt: '2026-02-01 10:00:00', createdAt: '2026-06-01 10:00:00');

    $response = $this->actingAs($this->owner)->get('/uz/my-games?sort=NEWEST')->assertOk();

    expect($response->viewData('sort'))->toBe('newest');
    expect($response->viewData('sets')->pluck('title')->all())->toBe(['Made last', 'Made first']);
});

it('keeps both sort parameters in the pagination links of both panels', function (): void {
    config(['games.hub_per_page' => 1]);
    myGameSet($this->owner, 'Set one');
    myGameSet($this->owner, 'Set two');
    myQuizSubject($this->owner, 'Quiz one');
    myQuizSubject($this->owner, 'Quiz two');

    $response = $this->actingAs($this->owner)->get('/uz/my-games?sort=newest&quiz_sort=oldest')->assertOk();

    $setsLink = $response->viewData('sets')->url(2);
    $quizLink = $response->viewData('quizSubjects')->url(2);

    expect($setsLink)->toContain('sort=newest')->toContain('quiz_sort=oldest')->toContain('page=2');
    expect($quizLink)->toContain('sort=newest')->toContain('quiz_sort=oldest')->toContain('quiz_page=2');
});

it('keeps the ordering when a stale page is clamped', function (): void {
    config(['games.hub_per_page' => 2]);
    myGameSet($this->owner, 'Only set');

    $this->actingAs($this->owner)
        ->get('/uz/my-games?sort=newest&page=99')
        ->assertRedirect(route('games.mine', ['locale' => 'uz', 'sort' => 'newest', 'tab' => 'sets', 'page' => 1]).'#hub-panel-sets');
});

it('keeps the ordering in the post-delete return url', function (): void {
    $set = myGameSet($this->owner, 'To delete', 'baraban', 'public');

    $this->actingAs($this->owner)
        ->from('/uz/my-games?game=baraban&sort=popular&quiz_sort=oldest&next=https://evil.example')
        ->delete(route('games.destroy', ['locale' => 'uz', 'contentSet' => $set]))
        ->assertRedirect(route('games.mine', ['locale' => 'uz', 'game' => 'baraban', 'sort' => 'popular', 'quiz_sort' => 'oldest']));
});

it('orders the quiz panel by its own parameter', function (): void {
    myQuizSubject($this->owner, 'Quiz made first', updatedAt: '2026-11-20 10:00:00', createdAt: '2026-01-01 10:00:00');
    myQuizSubject($this->owner, 'Quiz made last', updatedAt: '2026-02-01 10:00:00', createdAt: '2026-06-01 10:00:00');

    $names = fn (string $query): array => $this->actingAs($this->owner)
        ->get('/uz/my-games?'.$query)
        ->assertOk()
        ->viewData('quizSubjects')
        ->pluck('model.name')
        ->all();

    expect($names('quiz_sort=newest'))->toBe(['Quiz made last', 'Quiz made first']);
    expect($names('quiz_sort=oldest'))->toBe(['Quiz made first', 'Quiz made last']);
    expect($names('quiz_sort=popular'))->toBe(['Quiz made first', 'Quiz made last']);
});

it('treats a sort value as something other than a filter', function (): void {
    myQuizSubject($this->owner, 'A quiz');

    $response = $this->actingAs($this->owner)->get('/uz/my-games?sort=newest')->assertOk();

    expect($response->viewData('hasFilters'))->toBeFalse();
    expect($response->viewData('currentTab'))->toBe('quiz');
});

it('carries the other panel ordering through each form', function (): void {
    myGameSet($this->owner, 'A set');
    myQuizSubject($this->owner, 'A quiz');

    $this->actingAs($this->owner)
        ->get('/uz/my-games?sort=popular&quiz_sort=oldest&game=baraban&q=abc&visibility=public')
        ->assertOk()
        ->assertSee('<input type="hidden" name="quiz_sort" value="oldest">', false)
        ->assertSee('<input type="hidden" name="sort" value="popular">', false)
        ->assertSee('<input type="hidden" name="game" value="baraban">', false)
        ->assertSee('<input type="hidden" name="q" value="abc">', false)
        ->assertSee('<input type="hidden" name="visibility" value="public">', false);
});

it('renders an array-shaped sort value without raising', function (): void {
    myGameSet($this->owner, 'A set');
    myQuizSubject($this->owner, 'A quiz');

    $this->actingAs($this->owner)
        ->get('/uz/my-games?sort[]=x&quiz_sort[]=y')
        ->assertOk()
        ->assertSee('<input type="hidden" name="quiz_sort" value="recent">', false)
        ->assertSee('<input type="hidden" name="sort" value="recent">', false);
});

it('clamps an out-of-range page instead of failing, under every ordering', function (string $query): void {
    config(['games.hub_per_page' => 2]);
    Redis::shouldReceive('hMget')->andReturn([null]);
    myGameSet($this->owner, 'Only set', playsCount: 3);

    $this->actingAs($this->owner)
        ->get('/uz/my-games?'.$query)
        ->assertRedirectContains('page=1');
})->with([
    'default ordering, huge page' => ['page=384307168202282327'],
    'popular ordering, huge page' => ['sort=popular&page=384307168202282327'],
    'popular ordering, page past the end' => ['sort=popular&page=99'],
    'popular ordering, page at the int ceiling' => ['sort=popular&page=9223372036854775807'],
]);

it('clamps an out-of-range page at the shipped page size', function (string $query): void {
    Redis::shouldReceive('hMget')->andReturn([null]);
    myGameSet($this->owner, 'Only set', playsCount: 3);

    $this->actingAs($this->owner)
        ->get('/uz/my-games?'.$query)
        ->assertRedirectContains('page=1');
})->with([
    'default ordering' => ['page=384307168202282327'],
    'default ordering at the int ceiling' => ['page=9223372036854775807'],
    'popular ordering' => ['sort=popular&page=384307168202282327'],
]);

it('keeps the ordering on the reset link of the filtered empty state', function (): void {
    Redis::shouldReceive('hMget')->andReturn([null]);
    myGameSet($this->owner, 'A set', 'baraban', 'public');

    $html = $this->actingAs($this->owner)
        ->get('/uz/my-games?game=jeopardy&sort=popular&quiz_sort=oldest')
        ->assertOk()
        ->getContent();

    $ordered = e(route('games.mine', ['locale' => 'uz', 'sort' => 'popular', 'quiz_sort' => 'oldest']));
    $bare = 'href="'.route('games.mine', ['locale' => 'uz']).'"';

    expect(substr_count($html, 'href="'.$ordered.'"'))->toBe(2);
    expect(substr_count($html, $bare.' class="mt-5'))->toBe(0);
});

it('breaks a tie in the popular ordering by the edit date, then by the id', function (): void {
    Redis::shouldReceive('hMget')->andReturn([null]);
    $older = myGameSet($this->owner, 'Tied older edit', updatedAt: '2026-01-01 10:00:00', playsCount: 7);
    $newer = myGameSet($this->owner, 'Tied newer edit', updatedAt: '2026-05-01 10:00:00', playsCount: 7);
    $sameA = myGameSet($this->owner, 'Same instant A', updatedAt: '2026-03-01 10:00:00', playsCount: 7);
    $sameB = myGameSet($this->owner, 'Same instant B', updatedAt: '2026-03-01 10:00:00', playsCount: 7);

    $ids = $this->actingAs($this->owner)
        ->get('/uz/my-games?sort=popular')
        ->assertOk()
        ->viewData('sets')
        ->pluck('id')
        ->map(fn ($id): int => (int) $id)
        ->all();

    expect($ids)->toBe([
        (int) $newer->getKey(),
        (int) max((int) $sameA->getKey(), (int) $sameB->getKey()),
        (int) min((int) $sameA->getKey(), (int) $sameB->getKey()),
        (int) $older->getKey(),
    ]);
});

it('keeps both sort parameters in the popular pagination links', function (): void {
    config(['games.hub_per_page' => 1]);
    Redis::shouldReceive('hMget')->andReturn([null]);
    myGameSet($this->owner, 'Set one', playsCount: 2);
    myGameSet($this->owner, 'Set two', playsCount: 1);

    $sets = $this->actingAs($this->owner)
        ->get('/uz/my-games?sort=popular&quiz_sort=oldest')
        ->assertOk()
        ->viewData('sets');

    expect($sets->url(2))->toContain('sort=popular')->toContain('quiz_sort=oldest')->toContain('page=2');
    expect($sets->lastPage())->toBe(2);
});

it('keeps the chosen ordering when the filters are reset', function (): void {
    Redis::shouldReceive('hMget')->andReturn([null]);
    myGameSet($this->owner, 'A set', 'baraban', 'public');

    $this->actingAs($this->owner)
        ->get('/uz/my-games?game=baraban&sort=popular&quiz_sort=oldest')
        ->assertOk()
        ->assertSee(e(route('games.mine', ['locale' => 'uz', 'sort' => 'popular', 'quiz_sort' => 'oldest'])), false);
});

it('offers a bare reset link when the ordering is the default one', function (): void {
    myGameSet($this->owner, 'A set', 'baraban', 'public');

    $this->actingAs($this->owner)
        ->get('/uz/my-games?game=baraban')
        ->assertOk()
        ->assertSee('href="'.route('games.mine', ['locale' => 'uz']).'"', false);
});

it('badges a private card and keeps the badge off a public one', function (): void {
    // Titles carrying neither label word, or a card would match its own name.
    myGameSet($this->owner, 'Alfa toplam', visibility: 'private');
    myGameSet($this->owner, 'Beta toplam', visibility: GameContentService::VISIBILITY_PUBLIC);

    $html = $this->actingAs($this->owner)->get('/uz/my-games')->assertOk()->getContent();
    $cards = Str::of($html)->explode('<article');

    $badge = function (string $card): ?string {
        preg_match('/<span\s+x-show="visibility !== \'public\'"([^>]*)>/', $card, $matches);

        return $matches[1] ?? null;
    };

    $private = $cards->first(fn (string $card): bool => str_contains($card, 'Alfa toplam'));
    $public = $cards->first(fn (string $card): bool => str_contains($card, 'Beta toplam'));

    expect($badge($private))->not->toBeNull()
        ->and($badge($private))->not->toContain('display: none')
        ->and($badge($public))->not->toBeNull()
        ->and($badge($public))->toContain('display: none')
        // Seeded as text only where it is true, so a reader that never runs the script
        // is not told a public set is private. The word still appears in the `x-text`
        // attribute, which is a script expression and not page text.
        ->and($private)->toContain('>'.e(__('games.private_label')).'</span>')
        ->and($public)->not->toContain('>'.e(__('games.private_label')).'</span>');
});

it('gives every card grid a column floor, so a card cannot break out of its track', function (): void {
    myGameSet($this->owner, 'Alfa toplam');

    $html = $this->actingAs($this->owner)->get('/uz/my-games')->assertOk()->getContent();

    $grids = [];
    preg_match_all('/<div class="(grid w-full[^"]*)"/', $html, $grids);

    expect($grids[1])->not->toBeEmpty();

    foreach ($grids[1] as $classes) {
        expect($classes)->toContain('grid-cols-1');
    }
});

it('gives the online-quiz panel grid the same column floor', function (): void {
    myQuizSubject($this->owner, 'Viktorina paneli');

    $html = $this->actingAs($this->owner)->get('/uz/games/online-quiz/subjects')->assertOk()->getContent();

    $grids = [];
    preg_match_all('/<div class="(grid w-full[^"]*)"/', $html, $grids);

    expect($grids[1])->not->toBeEmpty();

    foreach ($grids[1] as $classes) {
        expect($classes)->toContain('grid-cols-1');
    }
});
