<?php

use App\Enums\SubscriptionStatus;
use App\Models\ContentSet;
use App\Models\FeatureUsage;
use App\Models\OnlineQuizSubject;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserAuditLog;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Games\GameContentService;
use App\Services\Games\GameSetQuota;
use Database\Seeders\EducationSeeder;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    $this->seed(PlansSeeder::class);
    Storage::fake('local');
    Cache::flush();
    config()->set('plans.game_set_enforced', true);
    config()->set('plans.game_set_fair_use', ['limit' => 100, 'window_days' => 30]);
    config()->set('edugames.online_quiz.token_secret', 'paid-unlimited-online-quiz-secret');
});

function unlimitedPlanSubscription(User $user, string $planCode, int $used = 0, bool $grandfathered = false): Subscription
{
    $plan = Plan::query()->where('code', $planCode)->firstOrFail();
    $start = now()->subDays(10);
    $end = now()->addDays(20);

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => $start,
        'ends_at' => $end,
        'current_period_starts_at' => $start,
        'current_period_ends_at' => $end,
        'legacy_unlimited_game_sets' => $grandfathered,
    ]);

    FeatureUsage::query()->create([
        'user_id' => $user->getKey(),
        'subscription_id' => $subscription->getKey(),
        'feature_key' => GameSetQuota::FEATURE,
        'period_starts_at' => $start,
        'period_ends_at' => $end,
    ])->forceFill(['used_count' => $used])->save();

    return $subscription;
}

function unlimitedQuizPayload(string $name = 'Cheksiz viktorina'): array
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
            'question_text' => 'Savol',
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

function seedRecentGameSets(User $user, int $count, int $daysAgo = 1, bool $trashed = false): void
{
    $at = now()->subDays($daysAgo);

    DB::table('content_sets')->insert(array_map(fn (): array => [
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $user->getKey(),
        'type' => GameContentService::SET_TYPE,
        'title' => 'Fair-use fixture',
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'status' => 'published',
        'config' => json_encode(['game_key' => GameContentService::GAME_TUG_OF_WAR]),
        'created_at' => $at,
        'updated_at' => $at,
        'deleted_at' => $trashed ? $at : null,
    ], range(1, $count)));
}

function seedRecentQuizSubjects(User $user, int $count, int $daysAgo = 1): void
{
    $at = now()->subDays($daysAgo);

    DB::table('online_quiz_subjects')->insert(array_map(fn (int $i): array => [
        'user_id' => $user->getKey(),
        'name' => 'Fair-use subject '.$i,
        'slug' => 'fair-use-subject-'.$i.'-'.Str::lower(Str::random(6)),
        'created_at' => $at,
        'updated_at' => $at,
    ], range(1, $count)));
}

function fairUseMessage(): string
{
    return (string) __('games.errors.game_set_fair_use_reached', ['limit' => 100, 'days' => 30]);
}

it('lets the unlimited plan create past the old allowance on both surfaces without metering', function (string $planCode, int $oldLimit): void {
    $user = User::factory()->create();
    unlimitedPlanSubscription($user, $planCode, used: $oldLimit);

    $this->actingAs($user)
        ->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_BARABAN))
        ->assertRedirect()
        ->assertSessionMissing('error');

    $user->unsetRelation('activeSubscription');

    $this->actingAs($user)
        ->post('/uz/games/online-quiz/subjects', unlimitedQuizPayload())
        ->assertRedirect()
        ->assertSessionMissing('error');

    expect(ContentSet::query()->where('owner_id', $user->getKey())->count())->toBe(1)
        ->and(OnlineQuizSubject::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and(FeatureUsage::query()->where('user_id', $user->getKey())->where('feature_key', GameSetQuota::FEATURE)->sum('used_count'))
        ->toEqual($oldLimit);
})->with([
    'vip' => ['vip', 40],
]);

it('refuses the 101st set in 30 days on both surfaces, counting deleted sets, and audits it', function (): void {
    $user = User::factory()->create();
    unlimitedPlanSubscription($user, 'vip');

    seedRecentGameSets($user, 59);
    seedRecentGameSets($user, 1, trashed: true);
    seedRecentQuizSubjects($user, 40);

    $this->actingAs($user)
        ->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))
        ->assertRedirect()
        ->assertSessionHas('error', fairUseMessage());

    $user->unsetRelation('activeSubscription');

    $this->actingAs($user)
        ->post('/uz/games/online-quiz/subjects', unlimitedQuizPayload())
        ->assertRedirect()
        ->assertSessionHas('error', fairUseMessage());

    expect(ContentSet::withTrashed()->where('owner_id', $user->getKey())->count())->toBe(60)
        ->and(OnlineQuizSubject::query()->where('user_id', $user->getKey())->count())->toBe(40)
        ->and(UserAuditLog::query()->where('user_id', $user->getKey())->where('action', 'game.content_set.fair_use_blocked')->count())
        ->toBe(2);
});

it('keeps a deleted quiz subject in the fair-use count so delete-and-create cannot dodge the cap', function (): void {
    $user = User::factory()->create();
    unlimitedPlanSubscription($user, 'vip');

    seedRecentGameSets($user, 99);
    $this->actingAs($user)
        ->post('/uz/games/online-quiz/subjects', unlimitedQuizPayload('Oxirgi'))
        ->assertSessionMissing('error');

    $subject = OnlineQuizSubject::query()->where('user_id', $user->getKey())->firstOrFail();

    $this->actingAs($user)
        ->delete('/uz/games/online-quiz/subjects/'.$subject->getKey())
        ->assertRedirect();

    expect(OnlineQuizSubject::query()->where('user_id', $user->getKey())->count())->toBe(0)
        ->and(app(GameSetQuota::class)->fairUseCreatedCount($user))->toBe(100);

    $user->unsetRelation('activeSubscription');

    $this->actingAs($user)
        ->post('/uz/games/online-quiz/subjects', unlimitedQuizPayload('Qayta'))
        ->assertRedirect()
        ->assertSessionHas('error', fairUseMessage());

    expect(OnlineQuizSubject::query()->where('user_id', $user->getKey())->count())->toBe(0);
});

it('forgets a deleted quiz subject once its creation falls outside the window', function (): void {
    $user = User::factory()->create();

    DB::table('online_quiz_subject_deletions')->insert([
        ['user_id' => $user->getKey(), 'subject_created_at' => now()->subDays(40), 'created_at' => now()],
        ['user_id' => $user->getKey(), 'subject_created_at' => now()->subDays(2), 'created_at' => now()],
    ]);

    expect(app(GameSetQuota::class)->fairUseCreatedCount($user))->toBe(1);
});

it('opens creation again once the window has moved past the old sets', function (): void {
    $user = User::factory()->create();
    unlimitedPlanSubscription($user, 'vip');

    seedRecentGameSets($user, 100, daysAgo: 29);

    $this->actingAs($user)
        ->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))
        ->assertSessionHas('error', fairUseMessage());

    $this->travel(2)->days();
    $user->unsetRelation('activeSubscription');

    $this->actingAs($user)
        ->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))
        ->assertRedirect()
        ->assertSessionMissing('error');
});

it('lets a paid account create its 100th set in the window', function (): void {
    $user = User::factory()->create();
    unlimitedPlanSubscription($user, 'vip');

    seedRecentGameSets($user, 99);

    $this->actingAs($user)
        ->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))
        ->assertRedirect()
        ->assertSessionMissing('error');

    expect(ContentSet::query()->where('owner_id', $user->getKey())->count())->toBe(100);
});

it('never applies the fair-use cap to an unmetered free account', function (): void {
    $user = User::factory()->create();
    app(FreeSubscriptionService::class)->ensure($user);
    $user->activeSubscription()->update(['legacy_unlimited_game_sets' => true]);
    $user->unsetRelation('activeSubscription');

    seedRecentGameSets($user, 120);

    $this->actingAs($user)
        ->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))
        ->assertRedirect()
        ->assertSessionMissing('error');
});

it('falls back to 100 sets in 30 days for an empty, invalid or non-positive setting', function (mixed $raw): void {
    config()->set('plans.game_set_fair_use', ['limit' => $raw, 'window_days' => $raw]);
    $quota = app(GameSetQuota::class);

    expect($quota->fairUseLimit())->toBe(100)
        ->and($quota->fairUseWindowDays())->toBe(30);
})->with([
    'null' => [null],
    'empty' => [''],
    'garbage' => ['garbage'],
    'zero' => ['0'],
    'zero int' => [0],
    'negative' => ['-5'],
    'boolean' => [true],
]);

it('reads a valid fair-use setting as given', function (): void {
    config()->set('plans.game_set_fair_use', ['limit' => '250', 'window_days' => 7]);
    $quota = app(GameSetQuota::class);

    expect($quota->fairUseLimit())->toBe(250)
        ->and($quota->fairUseWindowDays())->toBe(7);
});
