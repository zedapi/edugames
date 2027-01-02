<?php

use App\Enums\SubscriptionStatus;
use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\EducationSubject;
use App\Models\FeatureUsage;
use App\Models\OnlineQuizSubject;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Games\GameContentService;
use App\Services\Games\GameSetQuota;
use App\Services\Games\OnlineQuizService;
use App\Services\Materials\MaterialUsageService;
use Database\Seeders\EducationSeeder;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Tests\Support\GameSetEdit;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    $this->seed(PlansSeeder::class);
    Storage::fake('local');
    Cache::flush();
    config()->set('plans.game_set_enforced', true);
    config()->set('edugames.online_quiz.token_secret', 'quota-test-online-quiz-secret');
});

function quotaEducationIds(): array
{
    $subject = EducationSubject::query()->with('grades:id')->whereHas('grades')->first();

    return [
        'grade' => $subject?->grades->first()?->getKey() ?? EducationGrade::query()->value('id'),
        'subject' => $subject?->getKey() ?? EducationSubject::query()->value('id'),
    ];
}

function quotaGamePayload(array $overrides = []): array
{
    $ids = quotaEducationIds();

    return array_replace_recursive([
        'title' => 'Kvota tekshiruvi',
        'description' => 'Limit uchun test toplami',
        'language' => 'uz',
        'grade_id' => $ids['grade'],
        'grade_ids' => [$ids['grade']],
        'subject_id' => (string) $ids['subject'],
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'questions' => array_map(fn (int $index): array => [
            'type' => 'test',
            'prompt' => 'Savol '.($index + 1),
            'correct_option' => 1,
            'options' => [['text' => 'A'], ['text' => 'B'], ['text' => 'C'], ['text' => 'D']],
        ], range(0, 4)),
    ], $overrides);
}

function quotaQuizPayload(array $overrides = []): array
{
    $ids = quotaEducationIds();

    return array_replace_recursive([
        'name' => 'Kvota viktorinasi',
        'description' => 'Limit uchun test viktorinasi',
        'language' => 'uz',
        'grade_id' => $ids['grade'],
        'grade_ids' => [$ids['grade']],
        'subject_id' => (string) $ids['subject'],
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'questions' => [
            [
                'question_text' => "Amir Temur qaysi shaharda tug'ilgan?",
                'option_a' => 'Samarqand',
                'option_b' => 'Shahrisabz',
                'option_c' => 'Buxoro',
                'option_d' => 'Toshkent',
                'correct_option' => 1,
                'time_limit_sec' => 30,
                'points' => 1000,
            ],
        ],
    ], $overrides);
}

function quotaPaidSubscription(User $user, string $planCode, bool $grandfathered, int $used): Subscription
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

    // used_count is not fillable, so the counter must be force-written.
    FeatureUsage::query()->create([
        'user_id' => $user->getKey(),
        'subscription_id' => $subscription->getKey(),
        'feature_key' => 'game_set',
        'period_starts_at' => $start,
        'period_ends_at' => $end,
    ])->forceFill(['used_count' => $used])->save();

    return $subscription;
}

it('holds one free allowance for each game and for online-quiz subjects', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games', quotaGamePayload(['game_key' => GameContentService::GAME_TUG_OF_WAR]))
        ->assertRedirect()
        ->assertSessionMissing('error');

    $user->unsetRelation('activeSubscription');

    // Same game, second set: this bucket is spent.
    $this->actingAs($user)
        ->post('/uz/games', quotaGamePayload([
            'game_key' => GameContentService::GAME_TUG_OF_WAR,
            'title' => 'Ikkinchi arqon',
        ]))
        ->assertSessionHas('error', __('games.errors.game_set_limit_reached_scoped', ['link' => __('games.errors.paid_plan_link')]));

    $user->unsetRelation('activeSubscription');

    // A different game is a different bucket and must still be open.
    $this->actingAs($user)
        ->post('/uz/games', quotaGamePayload([
            'game_key' => GameContentService::GAME_BARABAN,
            'title' => 'Baraban toplami',
        ]))
        ->assertRedirect()
        ->assertSessionMissing('error');

    $user->unsetRelation('activeSubscription');

    // So is the online-quiz surface, which is not a game key.
    $this->actingAs($user)
        ->post('/uz/games/online-quiz/subjects', quotaQuizPayload())
        ->assertRedirect()
        ->assertSessionMissing('error');

    $user->unsetRelation('activeSubscription');

    $this->actingAs($user)
        ->post('/uz/games/online-quiz/subjects', quotaQuizPayload(['name' => 'Ikkinchi viktorina']))
        ->assertSessionHas('error', __('games.errors.game_set_limit_reached_scoped', ['link' => __('games.errors.paid_plan_link')]));

    expect(ContentSet::query()->where('owner_id', $user->getKey())->count())->toBe(2)
        ->and(OnlineQuizSubject::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and(FeatureUsage::query()->where('user_id', $user->getKey())->where('feature_key', 'game_set')->pluck('used_count', 'scope')->sortKeys()->all())
        ->toBe([
            GameContentService::GAME_BARABAN => 1,
            GameSetQuota::SURFACE_ONLINE_QUIZ => 1,
            GameContentService::GAME_TUG_OF_WAR => 1,
        ]);
});

it('links the free-limit refusal to the pricing page from inside its sentence', function (): void {
    $user = User::factory()->create();
    $link = __('games.errors.paid_plan_link');
    $action = ['label' => $link, 'url' => '/uz/pricing'];

    $this->actingAs($user)
        ->post('/uz/games', quotaGamePayload(['game_key' => GameContentService::GAME_TUG_OF_WAR]))
        ->assertSessionMissing('error');

    $user->unsetRelation('activeSubscription');

    $this->actingAs($user)
        ->from('/uz/games/create?game='.GameContentService::GAME_TUG_OF_WAR)
        ->post('/uz/games', quotaGamePayload(['game_key' => GameContentService::GAME_TUG_OF_WAR, 'title' => 'Ikkinchi']))
        ->assertSessionHas('error_action', $action);

    expect(session('error'))->toContain($link)->not->toContain(':link');

    $this->actingAs($user)
        ->get('/uz/games/create?game='.GameContentService::GAME_TUG_OF_WAR)
        ->assertOk()
        ->assertSee('data-creation-limit-variant="alert"', false)
        ->assertSee('href="/uz/pricing"', false)
        ->assertDontSee('action: '.Illuminate\Support\Js::from($action), false);
});

it('draws every surface from one pool on a pooled plan', function (): void {
    $user = User::factory()->create();
    quotaPaidSubscription($user, 'gift', grandfathered: false, used: 9);

    // One left in the shared pool: the game takes it.
    $this->actingAs($user)
        ->post('/uz/games', quotaGamePayload(['game_key' => GameContentService::GAME_BARABAN]))
        ->assertRedirect()
        ->assertSessionMissing('error');

    $user->unsetRelation('activeSubscription');

    // A different surface cannot open a second bucket on a pooled plan.
    $this->actingAs($user)
        ->post('/uz/games/online-quiz/subjects', quotaQuizPayload())
        ->assertSessionHas('error', __('games.errors.game_set_limit_reached', ['link' => __('games.errors.higher_plan_link')]));

    expect(OnlineQuizSubject::query()->where('user_id', $user->getKey())->count())->toBe(0)
        ->and(FeatureUsage::query()->where('user_id', $user->getKey())->where('feature_key', 'game_set')->pluck('used_count', 'scope')->all())
        ->toBe(['' => 10]);
});

it('blocks a pooled-plan subscriber who has spent the plan allowance', function (): void {
    $user = User::factory()->create();
    quotaPaidSubscription($user, 'gift', grandfathered: false, used: 10);

    $this->actingAs($user)
        ->post('/uz/games', quotaGamePayload())
        ->assertRedirect()
        ->assertSessionHas('error', __('games.errors.game_set_limit_reached', ['link' => __('games.errors.higher_plan_link')]));

    expect(ContentSet::query()->where('owner_id', $user->getKey())->count())->toBe(0);
});

it('exempts a subscription that predates the quota even at the cap', function (): void {
    $user = User::factory()->create();
    quotaPaidSubscription($user, 'gift', grandfathered: true, used: 10);

    $this->actingAs($user)
        ->post('/uz/games', quotaGamePayload())
        ->assertRedirect();

    expect(ContentSet::query()->where('owner_id', $user->getKey())->count())->toBe(1);
});

it('ends the pre-quota exemption on the next activation', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create();
    $subscription = quotaPaidSubscription($user, 'vip', grandfathered: true, used: 40);
    $vip = Plan::query()->where('code', 'vip')->firstOrFail();
    $provider = PaymentProvider::query()->create(['code' => 'click', 'name' => 'Click', 'is_active' => true]);

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $vip->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $vip->price_minor,
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => ['change_type' => 'renewal'],
        'expires_at' => $now->copy()->addHour(),
    ]);

    app(CheckoutService::class)->confirmPaid($intent, 'ext-quota-renewal', []);

    expect($subscription->refresh()->legacy_unlimited_game_sets)->toBeFalse();
});

it('does not meter creation while the quota flag is off', function (): void {
    config()->set('plans.game_set_enforced', false);

    $user = User::factory()->create();

    $this->actingAs($user)->post('/uz/games', quotaGamePayload())->assertRedirect();
    $user->unsetRelation('activeSubscription');
    $this->actingAs($user)->post('/uz/games', quotaGamePayload(['title' => 'Ikkinchi toplam']))->assertRedirect();

    expect(ContentSet::query()->where('owner_id', $user->getKey())->count())->toBe(2)
        ->and(FeatureUsage::query()->where('feature_key', 'game_set')->count())->toBe(0);
});

it('scopes a migrated tug-of-war grant and grandfathers the account holding it', function (): void {
    $user = User::factory()->create();
    $free = Plan::query()->where('code', 'free')->firstOrFail();
    $start = now()->subDays(5);

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $free->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'free',
        'starts_at' => $start,
        'ends_at' => now()->addDays(25),
        'current_period_starts_at' => $start,
        'current_period_ends_at' => now()->addDays(25),
    ]);

    // Re-create the pre-migration state: the grant was spent under the old key.
    DB::table('feature_usages')->insert([
        'user_id' => $user->getKey(),
        'subscription_id' => $subscription->getKey(),
        'feature_key' => 'tug_of_war',
        'period_starts_at' => $start,
        'period_ends_at' => now()->addDays(25),
        'used_count' => 1,
        'created_at' => now(),
        'updated_at' => now(),
    ]);
    DB::table('feature_usages')->where('feature_key', 'game_set')->delete();

    $migration = require database_path('migrations/2026_08_08_130000_introduce_shared_game_set_quota.php');
    $migration->up();

    // Production order: scoping runs after the consolidation, so the grant it
    // renamed lands in the bucket it was always spent on.
    $scoping = require database_path('migrations/2026_09_13_100000_scope_game_set_quota_per_surface.php');
    $scoping->up();

    expect(DB::table('feature_usages')->where('feature_key', 'tug_of_war')->count())->toBe(0)
        ->and(DB::table('feature_usages')->where('feature_key', 'game_set')->value('scope'))
        ->toBe(GameContentService::GAME_TUG_OF_WAR)
        ->and((bool) DB::table('subscriptions')->where('id', $subscription->getKey())->value('legacy_unlimited_game_sets'))
        ->toBeTrue();

    // An account active at the cutover is grandfathered, so the carried grant
    // no longer refuses it — that is what the owner chose over a retroactive cap.
    $this->actingAs($user)
        ->post('/uz/games', quotaGamePayload())
        ->assertRedirect()
        ->assertSessionMissing('error');

    expect(ContentSet::query()->where('owner_id', $user->getKey())->count())->toBe(1);
});

it('refreshes the spent free grant when the user buys a paid plan', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create();

    // Spend the single lifetime set the free plan grants.
    $this->actingAs($user)->post('/uz/games', quotaGamePayload())->assertRedirect();
    $user->unsetRelation('activeSubscription');

    $this->actingAs($user)
        ->post('/uz/games', quotaGamePayload(['title' => 'Ikkinchi toplam']))
        ->assertSessionHas('error', __('games.errors.game_set_limit_reached_scoped', ['link' => __('games.errors.paid_plan_link')]));
    $user->unsetRelation('activeSubscription');

    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $provider = PaymentProvider::query()->create(['code' => 'click', 'name' => 'Click', 'is_active' => true]);

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plus->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $plus->price_minor,
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => ['change_type' => 'new'],
        'expires_at' => $now->copy()->addHour(),
    ]);

    app(CheckoutService::class)->confirmPaid($intent, 'ext-free-to-paid-game-set', []);
    $user->unsetRelation('activeSubscription');

    $snapshot = app(GameSetQuota::class)->snapshot($user->refresh(), GameContentService::GAME_TUG_OF_WAR);

    expect($snapshot['limit'])->toBe(25)
        ->and($snapshot['used'])->toBe(0)
        ->and($snapshot['unlimited'])->toBeFalse()
        ->and($snapshot['allowed'])->toBeTrue();

    $user->unsetRelation('activeSubscription');

    $this->actingAs($user)
        ->post('/uz/games', quotaGamePayload(['title' => 'Pullik toplam']))
        ->assertSessionMissing('error');

    expect(ContentSet::query()->where('owner_id', $user->getKey())->count())->toBe(2);
});

// Regression: an absent entitlement resolves to the least-privileged tier. A
// spent free grant, an expired paid plan, or a lapsed seat mirror must all read
// as the free plan for the tug-of-war question ceiling, never as the paid one.
it('treats a user with no active subscription as being on the free plan', function (): void {
    $quota = app(\App\Services\Games\GameSetQuota::class);
    $freePlan = Plan::query()->where('code', 'free')->firstOrFail();

    $lapsed = User::factory()->create();
    Subscription::query()->create([
        'user_id' => $lapsed->getKey(),
        'plan_id' => $freePlan->getKey(),
        'status' => SubscriptionStatus::Expired->value,
        'source' => 'free',
        'current_period_starts_at' => now()->subMonths(2),
        'current_period_ends_at' => now()->subMonth(),
        'starts_at' => now()->subMonths(2),
        'ends_at' => now()->subMonth(),
    ]);

    expect($quota->onFreePlan($lapsed->fresh()))->toBeTrue();

    $premium = User::factory()->create();
    Subscription::query()->create([
        'user_id' => $premium->getKey(),
        'plan_id' => Plan::query()->where('code', 'premium')->firstOrFail()->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonth(),
        'starts_at' => now(),
        'ends_at' => now()->addMonth(),
    ]);

    expect($quota->onFreePlan($premium->fresh()))->toBeFalse();

    $fresh = User::factory()->create();

    expect($quota->onFreePlan($fresh))->toBeTrue();
});

// A subscribed plan that omits its game_set row must meter, not exempt:
// consume() then refuses, so the absent row denies instead of granting
// unlimited set creation.
it('meters a subscribed user whose plan omits the game_set feature row', function (): void {
    config()->set('plans.game_set_enforced', true);

    $user = User::factory()->create();
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();

    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $premium->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonth(),
        'starts_at' => now(),
        'ends_at' => now()->addMonth(),
    ]);

    $premium->features()->where('feature_key', 'game_set')->delete();

    $quota = app(\App\Services\Games\GameSetQuota::class);

    expect($quota->enforced($user->fresh()))->toBeTrue()
        ->and(fn () => $quota->consume($user->fresh(), GameContentService::GAME_TUG_OF_WAR))
        ->toThrow(\App\Exceptions\MaterialLimitException::class);
});

// An update cannot move a set to another surface: re-keying a spent tug-of-war
// set as baraban would leave that bucket spent while the set lands on the still
// open baraban one, and the board would carry its old size past the new cap.
it('pins an update to the surface the set was created on', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games', quotaGamePayload(['game_key' => GameContentService::GAME_TUG_OF_WAR]))
        ->assertRedirect()
        ->assertSessionMissing('error');

    $set = ContentSet::query()->where('owner_id', $user->getKey())->latest('id')->firstOrFail();
    $user->unsetRelation('activeSubscription');

    // Same payload shape as a baraban set: only the key differs.
    $this->actingAs($user)
        ->put('/uz/games/'.$set->uuid, GameSetEdit::opened($set, quotaGamePayload([
            'game_key' => GameContentService::GAME_BARABAN,
            'title' => 'Baraban deb qayta kalitlash',
        ])))
        ->assertRedirect()
        ->assertSessionHasNoErrors();

    expect(data_get($set->fresh()->config, 'game_key'))->toBe(GameContentService::GAME_TUG_OF_WAR);

    $user->unsetRelation('activeSubscription');

    // The baraban bucket was not moved: one baraban set still opens, the next is refused.
    $this->actingAs($user)
        ->post('/uz/games', quotaGamePayload([
            'game_key' => GameContentService::GAME_BARABAN,
            'title' => 'Baraban toplami',
        ]))
        ->assertRedirect()
        ->assertSessionMissing('error');

    $user->unsetRelation('activeSubscription');

    $this->actingAs($user)
        ->post('/uz/games', quotaGamePayload([
            'game_key' => GameContentService::GAME_BARABAN,
            'title' => 'Ikkinchi baraban',
        ]))
        ->assertSessionHas('error', __('games.errors.game_set_limit_reached_scoped', ['link' => __('games.errors.paid_plan_link')]));

    $user->unsetRelation('activeSubscription');

    $this->actingAs($user)
        ->post('/uz/games', quotaGamePayload([
            'game_key' => GameContentService::GAME_TUG_OF_WAR,
            'title' => 'Ikkinchi arqon',
        ]))
        ->assertSessionHas('error', __('games.errors.game_set_limit_reached_scoped', ['link' => __('games.errors.paid_plan_link')]));

    $surfaces = ContentSet::query()
        ->where('owner_id', $user->getKey())
        ->get()
        ->map(fn (ContentSet $row): string => (string) data_get($row->config, 'game_key'))
        ->countBy()
        ->sortKeys()
        ->all();

    expect($surfaces)->toBe([
        GameContentService::GAME_BARABAN => 1,
        GameContentService::GAME_TUG_OF_WAR => 1,
    ]);
});

// Only a quota refusal is answered as "limit reached"; any other failure inside
// the meter (a lost connection, a deadlock) must surface on both create paths.
it('does not answer a failure inside the meter as a limit refusal', function (): void {
    $user = User::factory()->create();

    $quota = Mockery::mock(GameSetQuota::class, [app(MaterialUsageService::class), app(FreeSubscriptionService::class)])
        ->makePartial();
    $quota->shouldReceive('consume')->andThrow(new RuntimeException('connection lost'));
    $quota->shouldNotReceive('rollback');
    $this->instance(GameSetQuota::class, $quota);

    $this->withoutExceptionHandling();

    expect(fn () => $this->actingAs($user)->post('/uz/games', quotaGamePayload()))
        ->toThrow(RuntimeException::class, 'connection lost');

    $user->unsetRelation('activeSubscription');

    expect(fn () => $this->actingAs($user)->post('/uz/games/online-quiz/subjects', quotaQuizPayload()))
        ->toThrow(RuntimeException::class, 'connection lost');

    expect(ContentSet::query()->where('owner_id', $user->getKey())->count())->toBe(0)
        ->and(OnlineQuizSubject::query()->where('user_id', $user->getKey())->count())->toBe(0);
});

it('gives the online-quiz allowance back when creating the subject fails after the meter took it', function (): void {
    $user = User::factory()->create();

    $quota = Mockery::mock(GameSetQuota::class, [app(MaterialUsageService::class), app(FreeSubscriptionService::class)])
        ->makePartial();
    $quota->shouldReceive('consume')->once()->passthru();
    $quota->shouldReceive('rollback')->once()->passthru();
    $this->instance(GameSetQuota::class, $quota);

    $this->partialMock(OnlineQuizService::class, function ($mock): void {
        $mock->shouldReceive('createSubject')->once()->andThrow(new RuntimeException('disk full'));
    });

    $this->withoutExceptionHandling();

    expect(fn () => $this->actingAs($user)->post('/uz/games/online-quiz/subjects', quotaQuizPayload()))
        ->toThrow(RuntimeException::class, 'disk full');

    expect(OnlineQuizSubject::query()->where('user_id', $user->getKey())->count())->toBe(0)
        ->and((int) FeatureUsage::query()
            ->where('user_id', $user->getKey())
            ->where('feature_key', 'game_set')
            ->where('scope', GameSetQuota::SURFACE_ONLINE_QUIZ)
            ->sum('used_count'))->toBe(0);
});

// An empty or unreadable PLANS_GAME_SET_ENFORCED line is an absent value, and
// an absent value keeps the meter on; only an explicit false switches it off.
it('keeps the game-set meter on when the enforcement flag is empty or unreadable', function (): void {
    $key = 'PLANS_GAME_SET_ENFORCED';
    $server = $_SERVER[$key] ?? null;
    $env = $_ENV[$key] ?? null;

    try {
        foreach (['' => true, 'garbage' => true, 'false' => false, '0' => false] as $raw => $enforced) {
            $_SERVER[$key] = $_ENV[$key] = (string) $raw;

            expect((require base_path('config/plans.php'))['game_set_enforced'])
                ->toBe($enforced, "PLANS_GAME_SET_ENFORCED='{$raw}'");
        }
    } finally {
        if ($server === null) {
            unset($_SERVER[$key]);
        } else {
            $_SERVER[$key] = $server;
        }

        if ($env === null) {
            unset($_ENV[$key]);
        } else {
            $_ENV[$key] = $env;
        }
    }
});
