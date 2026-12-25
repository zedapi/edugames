<?php

use App\Enums\SubscriptionStatus;
use App\Models\ContentSet;
use App\Models\FeatureUsage;
use App\Models\MediaAsset;
use App\Models\OnlineQuizSubject;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserAuditLog;
use App\Services\Games\CreationGate;
use App\Services\Games\GameBuilderDraftService;
use App\Services\Games\GameContentService;
use App\Services\Games\GameSetQuota;
use Database\Seeders\EducationSeeder;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Log\Events\MessageLogged;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Monolog\Handler\NullHandler;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    $this->seed(PlansSeeder::class);
    Storage::fake('local');
    Cache::flush();
    config()->set('plans.game_set_enforced', true);
    config()->set('plans.game_set_fair_use', ['limit' => 100, 'window_days' => 30]);
    config()->set('edugames.online_quiz.token_secret', 'builder-limit-online-quiz-secret');
});

dataset('creationSurfaces', [
    'tug of war' => [GameContentService::GAME_TUG_OF_WAR],
    'baraban' => [GameContentService::GAME_BARABAN],
    'true false' => [GameContentService::GAME_TRUE_FALSE],
    'match pairs' => [GameContentService::GAME_MATCH_PAIRS],
    'grouping' => [GameContentService::GAME_GROUPING],
    'jeopardy' => [GameContentService::GAME_JEOPARDY],
    'tickets' => [GameContentService::GAME_TICKETS],
    'online quiz' => [GameSetQuota::SURFACE_ONLINE_QUIZ],
]);

dataset('refusalReasons', [
    'free scoped used' => [CreationGate::REASON_FREE_SCOPED_USED],
    'monthly exhausted' => [CreationGate::REASON_MONTHLY_EXHAUSTED],
    'plan exhausted' => [CreationGate::REASON_PLAN_EXHAUSTED],
    'fair use' => [CreationGate::REASON_FAIR_USE],
]);

function bluSubscription(User $user, string $planCode, ?Carbon $start = null, ?Carbon $end = null): Subscription
{
    $start ??= now()->subDays(10);
    $end ??= now()->addDays(80);

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', $planCode)->firstOrFail()->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => $start,
        'ends_at' => $end,
        'current_period_starts_at' => $start,
        'current_period_ends_at' => $end,
    ]);
    $user->unsetRelation('activeSubscription');

    return $subscription;
}

function bluSpend(User $user, string $surface, int $used): void
{
    $quota = app(GameSetQuota::class);
    $quota->enforced($user);
    $quota->snapshot($user, $surface);

    FeatureUsage::query()
        ->where('user_id', $user->getKey())
        ->where('feature_key', GameSetQuota::FEATURE)
        ->where('scope', $quota->scoped($user) ? $surface : '')
        ->latest('id')
        ->firstOrFail()
        ->forceFill(['used_count' => $used])
        ->save();

    $user->unsetRelation('activeSubscription');
}

function bluSeedRecentSets(User $user, int $count): void
{
    $at = now()->subDay();

    DB::table('content_sets')->insert(array_map(fn (): array => [
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $user->getKey(),
        'type' => GameContentService::SET_TYPE,
        'title' => 'Fair-use fixture',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'status' => 'published',
        'config' => json_encode(['game_key' => GameContentService::GAME_BARABAN]),
        'created_at' => $at,
        'updated_at' => $at,
    ], range(1, $count)));
}

function bluUserFor(string $reason): User
{
    $user = User::factory()->create();

    match ($reason) {
        CreationGate::REASON_MONTHLY_EXHAUSTED => bluSubscription($user, 'plus'),
        CreationGate::REASON_PLAN_EXHAUSTED => bluSubscription($user, 'gift'),
        CreationGate::REASON_FAIR_USE => bluSubscription($user, 'vip'),
        default => null,
    };

    return $user;
}

function bluExhaust(User $user, string $reason, string $surface): void
{
    match ($reason) {
        CreationGate::REASON_FREE_SCOPED_USED => bluSpend($user, $surface, 1),
        CreationGate::REASON_MONTHLY_EXHAUSTED => bluSpend($user, $surface, 25),
        CreationGate::REASON_PLAN_EXHAUSTED => bluSpend($user, $surface, 10),
        CreationGate::REASON_FAIR_USE => (function () use ($user): void {
            config()->set('plans.game_set_fair_use.limit', 2);
            bluSeedRecentSets($user, 2);
        })(),
    };
}

function bluCreateUrl(string $surface): string
{
    return $surface === GameSetQuota::SURFACE_ONLINE_QUIZ
        ? '/uz/games/online-quiz/create'
        : '/uz/games/create?game='.str_replace('_', '-', $surface);
}

function bluHubCreateHref(string $surface): string
{
    return $surface === GameSetQuota::SURFACE_ONLINE_QUIZ
        ? route('games.online-quiz.subjects.create', ['locale' => 'uz'])
        : bluCreateUrl($surface);
}

function bluStoreUrl(string $surface): string
{
    return $surface === GameSetQuota::SURFACE_ONLINE_QUIZ ? '/uz/games/online-quiz/subjects' : '/uz/games';
}

function bluQuizPayload(string $name = 'Limit viktorinasi'): array
{
    $payload = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR);

    return [
        'name' => $name,
        'description' => 'Viktorina',
        'language' => 'uz',
        'grade_id' => $payload['grade_id'],
        'grade_ids' => $payload['grade_ids'],
        'subject_id' => 'other',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'questions' => [[
            'question_text' => 'Savol matni',
            'option_a' => 'A',
            'option_b' => 'B',
            'option_c' => 'C',
            'option_d' => 'D',
            'correct_option' => 1,
            'time_limit_sec' => 30,
            'points' => 1000,
        ]],
    ];
}

function bluPayload(string $surface, array $overrides = []): array
{
    return $surface === GameSetQuota::SURFACE_ONLINE_QUIZ
        ? array_replace(bluQuizPayload(), $overrides)
        : GameSetFactory::payload($surface, $overrides);
}

function bluCreatedCount(User $user, string $surface): int
{
    if ($surface === GameSetQuota::SURFACE_ONLINE_QUIZ) {
        return OnlineQuizSubject::query()->where('user_id', $user->getKey())->count();
    }

    return ContentSet::query()
        ->where('owner_id', $user->getKey())
        ->where('config->game_key', $surface)
        ->count();
}

/**
 * @return ArrayObject<int, MessageLogged>
 */
function bluCaptureLogs(): ArrayObject
{
    config()->set('logging.channels.builder_limit_capture', [
        'driver' => 'monolog',
        'handler' => NullHandler::class,
        'level' => 'debug',
    ]);
    Log::setDefaultDriver('builder_limit_capture');

    $logs = new ArrayObject;
    Event::listen(MessageLogged::class, function (MessageLogged $event) use ($logs): void {
        $logs->append($event);
    });

    return $logs;
}

/**
 * @param  ArrayObject<int, MessageLogged>  $logs
 * @return list<array<string, mixed>>
 */
function bluLogged(ArrayObject $logs, string $message): array
{
    return array_values(array_map(
        fn (MessageLogged $event): array => $event->context,
        array_filter($logs->getArrayCopy(), fn (MessageLogged $event): bool => $event->message === $message && $event->level === 'info'),
    ));
}

function bluPanelHtml(TestResponse $response): string
{
    $html = (string) $response->getContent();
    $start = strpos($html, 'data-creation-limit="');

    return $start === false ? '' : substr($html, $start, strpos($html, '</section>', $start) - $start);
}

function bluAssertPanel(TestResponse $response, string $reason): void
{
    $response->assertOk()
        ->assertSee('data-creation-limit="'.$reason.'"', false)
        ->assertSee('data-creation-limit-variant="page"', false)
        ->assertDontSee('gameContentBuilder(', false)
        ->assertDontSee('groupingBuilder(', false)
        ->assertDontSee('<form method="POST"', false);
}

it('replaces the builder with the free-limit panel and offers the existing set, the plans and the unused games', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))
        ->assertSessionMissing('error');
    $set = ContentSet::query()->where('owner_id', $user->getKey())->firstOrFail();
    $user->unsetRelation('activeSubscription');

    $response = $this->actingAs($user)->get('/uz/games/create?game=tug-of-war');

    bluAssertPanel($response, CreationGate::REASON_FREE_SCOPED_USED);
    $response
        ->assertSee(__('games.creation_gate.title.free_scoped_used'))
        ->assertSee(__('games.creation_gate.actions.edit_existing'))
        ->assertSee('href="'.route('games.edit', ['locale' => 'uz', 'contentSet' => $set]).'"', false)
        ->assertSee('href="'.route('games.show', ['locale' => 'uz', 'contentSet' => $set]).'"', false)
        ->assertSee('href="/uz/pricing"', false)
        ->assertSee(__('games.creation_gate.free_games_title'))
        ->assertSee('href="/uz/games/create?game=match-pairs"', false)
        ->assertSee('href="'.route('games.online-quiz.subjects.create', ['locale' => 'uz']).'"', false)
        ->assertDontSee('href="/uz/games/create?game=tug-of-war"', false);

    $this->actingAs($user)
        ->get('/uz/games/create?game=match-pairs')
        ->assertOk()
        ->assertDontSee('data-creation-limit=', false)
        ->assertSee('<form method="POST"', false);
});

it('offers only the viewer\'s own set when another account holds a newer one on the same game', function (string $surface): void {
    $viewer = User::factory()->create();
    $other = User::factory()->create();

    $this->actingAs($viewer)->post(bluStoreUrl($surface), bluPayload($surface))->assertSessionMissing('error');
    $this->travel(5)->minutes();
    $this->actingAs($other)->post(bluStoreUrl($surface), bluPayload($surface))->assertSessionMissing('error');
    $viewer->unsetRelation('activeSubscription');

    $own = $surface === GameSetQuota::SURFACE_ONLINE_QUIZ
        ? route('games.online-quiz.subjects.edit', ['locale' => 'uz', 'subject' => OnlineQuizSubject::query()->where('user_id', $viewer->getKey())->firstOrFail()])
        : route('games.edit', ['locale' => 'uz', 'contentSet' => ContentSet::query()->where('owner_id', $viewer->getKey())->firstOrFail()]);
    $foreign = $surface === GameSetQuota::SURFACE_ONLINE_QUIZ
        ? route('games.online-quiz.subjects.edit', ['locale' => 'uz', 'subject' => OnlineQuizSubject::query()->where('user_id', $other->getKey())->firstOrFail()])
        : route('games.edit', ['locale' => 'uz', 'contentSet' => ContentSet::query()->where('owner_id', $other->getKey())->firstOrFail()]);

    $response = $this->actingAs($viewer)->get(bluCreateUrl($surface));

    bluAssertPanel($response, CreationGate::REASON_FREE_SCOPED_USED);
    expect(bluPanelHtml($response))->toContain('href="'.$own.'"')->not->toContain('href="'.$foreign.'"');
})->with([
    'tug of war' => [GameContentService::GAME_TUG_OF_WAR],
    'online quiz' => [GameSetQuota::SURFACE_ONLINE_QUIZ],
]);

it('shows the renewal date of a spent monthly allowance on its clamped anniversary', function (string $now, ?string $periodEnd, string $expected, ?string $line = null): void {
    Carbon::setTestNow(Carbon::parse($now));
    $user = User::factory()->create();
    bluSubscription(
        $user,
        'plus',
        Carbon::parse('2026-01-31 10:00:00'),
        Carbon::parse($periodEnd ?? '2027-01-31 10:00:00'),
    );
    bluSpend($user, GameContentService::GAME_TUG_OF_WAR, 25);

    $gate = app(GameSetQuota::class)->creationGate($user, GameContentService::GAME_TUG_OF_WAR);

    expect($gate->allowed)->toBeFalse()
        ->and($gate->reason)->toBe(CreationGate::REASON_MONTHLY_EXHAUSTED)
        ->and($gate->renewsAt?->format('d.m.Y'))->toBe($expected);

    $response = $this->actingAs($user)->get('/uz/games/create?game=tug-of-war');

    bluAssertPanel($response, CreationGate::REASON_MONTHLY_EXHAUSTED);
    $response->assertSee($line ?? __('games.creation_gate.renews_on', ['date' => $expected]));

    Carbon::setTestNow();
})->with([
    'february clamps to its last day' => ['2026-02-15 12:00:00', null, '28.02.2026'],
    'march returns to the 31st' => ['2026-03-05 12:00:00', null, '31.03.2026'],
    'before the first anniversary' => ['2026-02-01 09:00:00', null, '28.02.2026'],
    'a period that ends first renews with it' => ['2026-02-10 12:00:00', '2026-02-20 10:00:00', '20.02.2026', 'Limit tarif uzaytirilganda yangilanadi.'],
]);

it('keeps the builder and warns when a monthly allowance is close to its end', function (int $used, ?int $left): void {
    $user = User::factory()->create();
    bluSubscription($user, 'plus');
    bluSpend($user, GameContentService::GAME_TUG_OF_WAR, $used);

    $response = $this->actingAs($user)->get('/uz/games/create?game=tug-of-war')->assertOk();

    $response->assertDontSee('data-creation-limit=', false)->assertSee('gameContentBuilder(', false);

    if ($left === null) {
        $response->assertDontSee('data-creation-near-limit', false);

        return;
    }

    $response->assertSee('data-creation-near-limit', false)
        ->assertSee(trans_choice('games.creation_gate.near_limit', $left, ['count' => $left]));
})->with([
    '23 of 25 leaves two' => [23, 2],
    '22 of 25 leaves three' => [22, 3],
    '24 of 25 leaves one' => [24, 1],
    '21 of 25 leaves four, no warning' => [21, null],
]);

it('never warns on an allowance that does not renew monthly', function (): void {
    $user = User::factory()->create();
    bluSubscription($user, 'gift');
    bluSpend($user, GameContentService::GAME_TUG_OF_WAR, 8);

    $this->actingAs($user)
        ->get('/uz/games/create?game=tug-of-war')
        ->assertOk()
        ->assertDontSee('data-creation-near-limit', false)
        ->assertDontSee('data-creation-limit=', false);
});

it('shows nothing to an unlimited plan until the fair-use cap, then the fair-use panel', function (): void {
    $user = User::factory()->create();
    bluSubscription($user, 'vip');
    bluSeedRecentSets($user, 99);

    $this->actingAs($user)
        ->get('/uz/games/create?game=tug-of-war')
        ->assertOk()
        ->assertDontSee('data-creation-limit=', false)
        ->assertDontSee('data-creation-near-limit', false);

    bluSeedRecentSets($user, 1);

    $response = $this->actingAs($user)->get('/uz/games/create?game=tug-of-war');

    bluAssertPanel($response, CreationGate::REASON_FAIR_USE);
    $response->assertSee(__('games.creation_gate.reason.fair_use', ['limit' => 100, 'days' => 30]));

    expect(bluPanelHtml($response))->toContain('href="'.route('support.create', ['locale' => 'uz']).'"')
        ->not->toContain('href="/uz/pricing"');

    $this->actingAs($user)
        ->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))
        ->assertRedirect();

    expect(bluCreatedCount($user, GameContentService::GAME_TUG_OF_WAR))->toBe(0)
        ->and(UserAuditLog::query()->where('user_id', $user->getKey())->where('action', 'game.content_set.fair_use_blocked')->count())->toBe(1);
});

it('refuses on store exactly when the builder gate refuses, for every reason and surface', function (string $reason, string $surface): void {
    $user = bluUserFor($reason);
    bluExhaust($user, $reason, $surface);
    $before = bluCreatedCount($user, $surface);
    $logs = bluCaptureLogs();

    $gate = app(GameSetQuota::class)->creationGate($user, $surface);
    $user->unsetRelation('activeSubscription');

    expect($gate->allowed)->toBeFalse()->and($gate->reason)->toBe($reason);

    bluAssertPanel($this->actingAs($user)->get(bluCreateUrl($surface)), $reason);

    $this->actingAs($user)
        ->from(bluCreateUrl($surface))
        ->post(bluStoreUrl($surface), bluPayload($surface))
        ->assertRedirect(bluCreateUrl($surface))
        ->assertSessionHasNoErrors();

    expect(bluCreatedCount($user, $surface))->toBe($before)
        ->and(bluLogged($logs, 'games.create_gate_shown'))->toBe([[
            'reason' => $reason,
            'game_key' => $surface,
            'plan_code' => $gate->planCode,
            'user_id' => (int) $user->getKey(),
            'country' => '',
        ]])
        ->and(bluLogged($logs, 'games.create_refused'))->toBe([[
            'reason' => $reason,
            'game_key' => $surface,
            'plan_code' => $gate->planCode,
            'user_id' => (int) $user->getKey(),
            'country' => '',
        ]]);
})->with('refusalReasons')->with('creationSurfaces');

it('accepts on store exactly when the builder gate allows, for every surface', function (string $surface): void {
    $user = User::factory()->create();
    $logs = bluCaptureLogs();

    expect(app(GameSetQuota::class)->creationGate($user, $surface)->allowed)->toBeTrue();
    $user->unsetRelation('activeSubscription');

    $this->actingAs($user)
        ->get(bluCreateUrl($surface))
        ->assertOk()
        ->assertDontSee('data-creation-limit=', false)
        ->assertSee('<form', false);

    $this->actingAs($user)
        ->post(bluStoreUrl($surface), bluPayload($surface))
        ->assertRedirect()
        ->assertSessionHasNoErrors()
        ->assertSessionMissing('error');

    expect(bluCreatedCount($user, $surface))->toBe(1)
        ->and(bluLogged($logs, 'games.create_refused'))->toBe([])
        ->and(bluLogged($logs, 'games.create_gate_shown'))->toBe([]);
})->with('creationSurfaces');

it('fails closed when the plan carries no game-set row', function (): void {
    $user = User::factory()->create();
    bluSubscription($user, 'plus');
    DB::table('plan_features')
        ->where('plan_id', Plan::query()->where('code', 'plus')->value('id'))
        ->where('feature_key', GameSetQuota::FEATURE)
        ->delete();

    $gate = app(GameSetQuota::class)->creationGate($user, GameContentService::GAME_TUG_OF_WAR);
    $user->unsetRelation('activeSubscription');

    expect($gate->allowed)->toBeFalse()->and($gate->reason)->toBe(CreationGate::REASON_PLAN_EXHAUSTED);

    bluAssertPanel($this->actingAs($user)->get('/uz/games/create?game=tug-of-war'), CreationGate::REASON_PLAN_EXHAUSTED);

    $this->actingAs($user)->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))->assertRedirect();

    expect(bluCreatedCount($user, GameContentService::GAME_TUG_OF_WAR))->toBe(0);
});

it('gates a missing, empty, unknown or array game parameter as the tug-of-war builder', function (string $query): void {
    $user = User::factory()->create();
    bluSpend($user, GameContentService::GAME_TUG_OF_WAR, 1);

    bluAssertPanel($this->actingAs($user)->get('/uz/games/create'.$query), CreationGate::REASON_FREE_SCOPED_USED);
})->with([
    'missing' => [''],
    'empty' => ['?game='],
    'unknown' => ['?game=nonsense'],
    'array' => ['?game[]=match-pairs'],
]);

it('keeps a saved draft untouched behind the panel and leaves editing open', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))
        ->assertSessionMissing('error');
    $set = ContentSet::query()->where('owner_id', $user->getKey())->firstOrFail();
    app(GameBuilderDraftService::class)->save($user, GameContentService::GAME_TUG_OF_WAR, ['title' => 'Qoralama'], null, (int) (microtime(true) * 1000));
    $user->unsetRelation('activeSubscription');

    bluAssertPanel($this->actingAs($user)->get('/uz/games/create?game=tug-of-war'), CreationGate::REASON_FREE_SCOPED_USED);

    $this->actingAs($user)
        ->getJson('/uz/games/drafts?game_key=tug_of_war')
        ->assertOk()
        ->assertJsonPath('data.payload.title', 'Qoralama');

    $this->actingAs($user)
        ->get(route('games.edit', ['locale' => 'uz', 'contentSet' => $set]))
        ->assertOk()
        ->assertDontSee('data-creation-limit=', false);
});

it('keeps the questions and the uploaded image in the builder when the store refuses a second tab', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))
        ->assertSessionMissing('error');
    $user->unsetRelation('activeSubscription');

    $upload = $this->actingAs($user)
        ->post('/uz/games/questions/image/upload', ['image' => UploadedFile::fake()->image('savol.png', 320, 320)])
        ->assertOk()
        ->json('data');
    $image = MediaAsset::query()->where('uuid', (string) $upload['media_uuid'])->firstOrFail();

    $payload = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR, ['title' => 'Ikkinchi tab toplami']);
    $payload['questions'][0]['prompt'] = 'IKKINCHI-TAB-SAVOLI';
    $payload['questions'][0]['temp_image_uuid'] = (string) $image->uuid;

    $this->actingAs($user)
        ->from('/uz/games/create?game=tug-of-war')
        ->post('/uz/games', $payload)
        ->assertRedirect('/uz/games/create?game=tug-of-war');

    $this->actingAs($user)
        ->get('/uz/games/create?game=tug-of-war')
        ->assertOk()
        ->assertSee('data-creation-limit="free_scoped_used"', false)
        ->assertSee('data-creation-limit-variant="alert"', false)
        ->assertSee('role="alert"', false)
        ->assertSee('gameContentBuilder(', false)
        ->assertSee('IKKINCHI-TAB-SAVOLI', false)
        ->assertSee((string) $image->uuid, false)
        ->assertSee('Ikkinchi tab toplami', false)
        ->assertDontSee('$store.toasts.push', false);

    expect(bluCreatedCount($user, GameContentService::GAME_TUG_OF_WAR))->toBe(1);
});

it('keeps the quiz subject form filled when the store refuses it', function (): void {
    $user = User::factory()->create();
    bluSpend($user, GameSetQuota::SURFACE_ONLINE_QUIZ, 1);

    $this->actingAs($user)
        ->from('/uz/games/online-quiz/create')
        ->post('/uz/games/online-quiz/subjects', bluQuizPayload('IKKINCHI-TAB-VIKTORINA'))
        ->assertRedirect('/uz/games/online-quiz/create');

    $this->actingAs($user)
        ->get('/uz/games/online-quiz/create')
        ->assertOk()
        ->assertSee('data-creation-limit-variant="alert"', false)
        ->assertSee('IKKINCHI-TAB-VIKTORINA', false)
        ->assertDontSee('$store.toasts.push', false);
});

it('logs a validation refusal with field names only and never the submitted values', function (string $surface): void {
    $user = User::factory()->create();
    $logs = bluCaptureLogs();
    $payload = $surface === GameSetQuota::SURFACE_ONLINE_QUIZ
        ? bluQuizPayload('X')
        : GameSetFactory::payload($surface, ['title' => 'X']);

    $this->actingAs($user)
        ->from(bluCreateUrl($surface))
        ->post(bluStoreUrl($surface), $payload)
        ->assertSessionHasErrors();

    $refused = bluLogged($logs, 'games.create_refused');

    expect($refused)->toHaveCount(1)
        ->and(array_keys($refused[0]))->toBe(['reason', 'game_key', 'plan_code', 'user_id', 'country', 'fields'])
        ->and($refused[0]['reason'])->toBe('validation')
        ->and($refused[0]['game_key'])->toBe($surface)
        ->and($refused[0]['plan_code'])->toBe('free')
        ->and($refused[0]['user_id'])->toBe((int) $user->getKey())
        ->and($refused[0]['fields'])->toContain($surface === GameSetQuota::SURFACE_ONLINE_QUIZ ? 'name' : 'title');

    $serialized = json_encode($refused[0]);

    expect($serialized)->not->toContain('QA-PROMPT')
        ->not->toContain('QA-LEFT')
        ->not->toContain('Savol matni')
        ->not->toContain((string) $user->email);
})->with([
    'tug of war' => [GameContentService::GAME_TUG_OF_WAR],
    'online quiz' => [GameSetQuota::SURFACE_ONLINE_QUIZ],
]);

it('collapses list indexes in logged field names and drops a game key outside the catalog', function (): void {
    $user = User::factory()->create();
    $logs = bluCaptureLogs();
    $payload = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR, ['game_key' => 'secret-free-text']);
    $payload['questions'][3]['prompt'] = '';

    $this->actingAs($user)->from('/uz/games/create')->post('/uz/games', $payload)->assertSessionHasErrors();

    $refused = bluLogged($logs, 'games.create_refused');

    expect($refused[0]['game_key'])->toBeNull()
        ->and($refused[0]['fields'])->each->not->toMatch('/\.\d+(\.|$)/')
        ->and(json_encode($refused[0]))->not->toContain('secret');
});

it('logs a busy refusal with the same allowed fields', function (): void {
    $user = User::factory()->create();
    Sleep::fake(syncWithCarbon: true);
    $logs = bluCaptureLogs();
    Cache::lock('game-set-create:'.$user->getKey(), 30)->get();

    $this->actingAs($user)
        ->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_MATCH_PAIRS))
        ->assertSessionHas('error', __('games.errors.game_set_busy'));

    expect(bluLogged($logs, 'games.create_refused'))->toBe([[
        'reason' => 'busy',
        'game_key' => GameContentService::GAME_MATCH_PAIRS,
        'plan_code' => 'free',
        'user_id' => (int) $user->getKey(),
        'country' => '',
    ]]);
});

it('marks the hub create action only for a signed-in user whose allowance is spent', function (string $hub, string $surface): void {
    $spent = User::factory()->create();
    bluSpend($spent, $surface, 1);
    $fresh = User::factory()->create();
    $badge = 'data-creation-limit-badge="free_scoped_used"';

    $this->actingAs($spent)
        ->get($hub)
        ->assertOk()
        ->assertSee($badge, false)
        ->assertSee(__('games.creation_gate.title.free_scoped_used'))
        ->assertSee('href="'.bluHubCreateHref($surface).'"', false);

    $this->actingAs($fresh)->get($hub)->assertOk()->assertDontSee('data-creation-limit-badge', false);
})->with([
    'tug of war' => ['/uz/games/tug-of-war', GameContentService::GAME_TUG_OF_WAR],
    'baraban' => ['/uz/games/baraban', GameContentService::GAME_BARABAN],
    'match pairs' => ['/uz/games/match-pairs', GameContentService::GAME_MATCH_PAIRS],
    'grouping' => ['/uz/games/grouping', GameContentService::GAME_GROUPING],
    'jeopardy' => ['/uz/games/jeopardy', GameContentService::GAME_JEOPARDY],
    'tickets' => ['/uz/games/tickets', GameContentService::GAME_TICKETS],
    'true false' => ['/uz/games/true-false', GameContentService::GAME_TRUE_FALSE],
    'online quiz' => ['/uz/games/online-quiz', GameSetQuota::SURFACE_ONLINE_QUIZ],
]);

it('shows a guest the hub unchanged', function (): void {
    $this->get('/uz/games/tug-of-war')
        ->assertOk()
        ->assertDontSee('data-creation-limit-badge', false)
        ->assertDontSee('href="/uz/games/create?game=tug-of-war"', false);
});
