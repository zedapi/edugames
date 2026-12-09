<?php

use App\Enums\SubscriptionStatus;
use App\Models\ContentSet;
use App\Models\FeatureUsage;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\GameSetQuota;
use App\Services\Materials\MaterialUsageService;
use Database\Seeders\EducationSeeder;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Sleep;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    $this->seed(PlansSeeder::class);
    Storage::fake('local');
    Cache::flush();
    config()->set('plans.game_set_enforced', true);
});

function monthlySubscription(User $user, string $planCode, int $startedDaysAgo = 10, int $runsDays = 80): Subscription
{
    return Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', $planCode)->firstOrFail()->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subDays($startedDaysAgo),
        'ends_at' => now()->addDays($runsDays),
        'current_period_starts_at' => now()->subDays($startedDaysAgo),
        'current_period_ends_at' => now()->addDays($runsDays),
    ]);
}

function monthlySubscriptionFrom(User $user, string $planCode, Carbon $start, int $months): Subscription
{
    $end = $start->copy()->addMonthsNoOverflow($months);

    return Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', $planCode)->firstOrFail()->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => $start,
        'ends_at' => $end,
        'current_period_starts_at' => $start,
        'current_period_ends_at' => $end,
    ]);
}

function seededGameSetRows(): array
{
    return DB::table('plan_features')
        ->join('plans', 'plans.id', '=', 'plan_features.plan_id')
        ->where('plan_features.feature_key', GameSetQuota::FEATURE)
        ->orderBy('plans.code')
        ->get(['plans.code', 'plan_features.limit_value', 'plan_features.unlimited', 'plan_features.period'])
        ->mapWithKeys(fn (object $row): array => [$row->code => [
            $row->limit_value === null ? null : (int) $row->limit_value,
            (bool) $row->unlimited,
            $row->period,
        ]])
        ->all();
}

function setGameSetRow(string $code, ?int $limit, bool $unlimited, string $period): void
{
    DB::table('plan_features')
        ->where('plan_id', Plan::query()->where('code', $code)->value('id'))
        ->where('feature_key', GameSetQuota::FEATURE)
        ->update(['limit_value' => $limit, 'unlimited' => $unlimited, 'period' => $period]);
}

function spendMonthlyAllowance(User $user, int $used): void
{
    $subscription = $user->activeSubscription()->firstOrFail();
    $anchor = app(App\Services\Materials\MaterialUsageService::class)
        ->anchorFor($subscription, $subscription->plan->features->firstWhere('feature_key', GameSetQuota::FEATURE));

    FeatureUsage::query()->create([
        'user_id' => $user->getKey(),
        'subscription_id' => $subscription->getKey(),
        'feature_key' => GameSetQuota::FEATURE,
        'period_starts_at' => $anchor,
        'period_ends_at' => $anchor->copy()->addMonth(),
    ])->forceFill(['used_count' => $used])->save();
}

function monthlyLimitMessage(): string
{
    return (string) __('games.errors.game_set_limit_reached_monthly', ['link' => __('games.errors.higher_plan_link')]);
}

it('seeds 25 a month for plus, 100 a month for premium and team, and unlimited for vip', function (): void {
    $rows = DB::table('plan_features')
        ->join('plans', 'plans.id', '=', 'plan_features.plan_id')
        ->where('plan_features.feature_key', GameSetQuota::FEATURE)
        ->pluck('plan_features.limit_value', 'plans.code')
        ->all();

    expect($rows['plus'])->toBe(25)
        ->and($rows['premium'])->toBe(100)
        ->and($rows['team'])->toBe(100)
        ->and($rows['vip'])->toBeNull();
});

it('refuses a creation past the monthly allowance and never refunds a delete', function (string $planCode, int $limit): void {
    $user = User::factory()->create();
    monthlySubscription($user, $planCode);
    spendMonthlyAllowance($user, $limit - 1);

    $this->actingAs($user)
        ->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))
        ->assertRedirect()
        ->assertSessionMissing('error');

    $set = ContentSet::query()->where('owner_id', $user->getKey())->firstOrFail();
    $set->delete();
    $user->unsetRelation('activeSubscription');

    $this->actingAs($user)
        ->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))
        ->assertRedirect()
        ->assertSessionHas('error', monthlyLimitMessage());

    expect(FeatureUsage::query()->where('user_id', $user->getKey())->sum('used_count'))->toEqual($limit);
})->with([
    'plus' => ['plus', 25],
    'premium' => ['premium', 100],
    'team' => ['team', 100],
]);

it('opens a fresh allowance each month inside one multi-month subscription', function (): void {
    $user = User::factory()->create();
    monthlySubscription($user, 'premium');
    spendMonthlyAllowance($user, 100);

    $this->actingAs($user)
        ->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))
        ->assertSessionHas('error', monthlyLimitMessage());

    $this->travel(25)->days();
    $user->unsetRelation('activeSubscription');

    $this->actingAs($user)
        ->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))
        ->assertRedirect()
        ->assertSessionMissing('error');

    $snapshot = app(GameSetQuota::class)->snapshot($user->refresh(), GameContentService::GAME_TUG_OF_WAR);

    expect($snapshot['used'])->toBe(1)
        ->and($snapshot['limit'])->toBe(100);
});

/**
 * The clock and the period start are both fixed and the expectation is a literal: a
 * relative start plus `addMonth()` restated the production arithmetic in the test, and
 * overflowed to 01.12 on any run where "40 days ago" landed on a 31st before a 30-day
 * month, which turned the suite red on the calendar rather than on a defect.
 */
it('keeps the window anchored to the subscription start rather than the calendar month', function (): void {
    $this->travelTo(Carbon::parse('2026-03-05 12:00:00'));

    $user = User::factory()->create();
    $subscription = monthlySubscriptionFrom($user, 'plus', Carbon::parse('2026-01-31 12:00:00'), 6);
    $feature = $subscription->plan->features->firstWhere('feature_key', GameSetQuota::FEATURE);

    $anchor = app(App\Services\Materials\MaterialUsageService::class)->anchorFor($subscription, $feature);

    expect($anchor->toDateTimeString())->toBe('2026-02-28 12:00:00');
});

it('opens each monthly bucket on the clamped anniversary of the period start', function (string $planCode, string $start, int $months, array $boundaries): void {
    $startAt = Carbon::parse($start);
    $this->travelTo($startAt);
    $subscription = monthlySubscriptionFrom(User::factory()->create(), $planCode, $startAt, $months);
    $feature = $subscription->plan->features->firstWhere('feature_key', GameSetQuota::FEATURE);
    $usage = app(MaterialUsageService::class);
    $previous = $startAt;

    expect($feature->period)->toBe('monthly');

    foreach ($boundaries as $boundary) {
        $at = Carbon::parse($boundary);

        $this->travelTo($at->copy()->subSecond());
        expect($usage->anchorFor($subscription, $feature)->toDateTimeString())->toBe($previous->toDateTimeString());

        $this->travelTo($at);
        expect($usage->anchorFor($subscription, $feature)->toDateTimeString())->toBe($at->toDateTimeString());

        $previous = $at;
    }
})->with([
    'team, 12 months from jan 31' => ['team', '2026-01-31 10:00:00', 12, [
        '2026-02-28 10:00:00', '2026-03-31 10:00:00', '2026-04-30 10:00:00', '2026-05-31 10:00:00',
        '2026-06-30 10:00:00', '2026-07-31 10:00:00', '2026-08-31 10:00:00', '2026-09-30 10:00:00',
        '2026-10-31 10:00:00', '2026-11-30 10:00:00', '2026-12-31 10:00:00',
    ]],
    'premium, jan 31 in a leap year' => ['premium', '2028-01-31 10:00:00', 3, ['2028-02-29 10:00:00', '2028-03-31 10:00:00']],
    'premium, jan 30' => ['premium', '2026-01-30 10:00:00', 3, ['2026-02-28 10:00:00', '2026-03-30 10:00:00']],
    'premium, jan 29' => ['premium', '2026-01-29 10:00:00', 3, ['2026-02-28 10:00:00', '2026-03-29 10:00:00']],
    'premium, jan 29 in a leap year' => ['premium', '2028-01-29 10:00:00', 3, ['2028-02-29 10:00:00', '2028-03-29 10:00:00']],
    'premium, 3 months from aug 31' => ['premium', '2026-08-31 10:00:00', 3, ['2026-09-30 10:00:00', '2026-10-31 10:00:00']],
]);

it('lets a jan 31 subscriber create again at the exact feb 28 boundary', function (): void {
    $user = User::factory()->create();
    $this->travelTo(Carbon::parse('2026-01-31 10:00:00'));
    monthlySubscriptionFrom($user, 'premium', now(), 3);
    $this->travelTo(Carbon::parse('2026-02-20 12:00:00'));
    spendMonthlyAllowance($user, 100);

    $this->actingAs($user)
        ->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))
        ->assertSessionHas('error', monthlyLimitMessage());

    $this->travelTo(Carbon::parse('2026-02-28 10:00:00'));
    $user->unsetRelation('activeSubscription');

    $this->actingAs($user)
        ->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))
        ->assertRedirect()
        ->assertSessionMissing('error');

    expect(ContentSet::query()->where('owner_id', $user->getKey())->count())->toBe(1);
});

it('moves seeded rows to the monthly model across the whole migration chain and leaves edited rows alone', function (): void {
    foreach (['plus' => 15, 'premium' => 25, 'vip' => 40, 'team' => 40] as $code => $limit) {
        setGameSetRow($code, $limit, false, 'subscription');
    }
    setGameSetRow('premium', 33, false, 'subscription');

    Log::spy();
    $unlimited = require database_path('migrations/2026_10_12_120000_make_paid_plan_game_sets_unlimited.php');
    $monthly = require database_path('migrations/2026_10_12_200000_set_monthly_game_set_quotas.php');

    $unlimited->up();
    $monthly->up();
    $afterChain = seededGameSetRows();
    $unlimited->up();
    $monthly->up();

    expect($afterChain)->toBe([
        'free' => [1, false, 'lifetime'],
        'gift' => [10, false, 'subscription'],
        'plus' => [25, false, 'monthly'],
        'premium' => [33, false, 'subscription'],
        'team' => [100, false, 'monthly'],
        'vip' => [null, true, 'subscription'],
    ])->and(seededGameSetRows())->toBe($afterChain);

    Log::shouldHaveReceived('warning')->withArgs(fn (string $message, array $context): bool => ($context['plan'] ?? null) === 'premium' && ($context['limit_value'] ?? null) === 33)->atLeast()->once();

    $monthly->down();
    $unlimited->down();

    expect(seededGameSetRows())->toMatchArray([
        'plus' => [15, false, 'subscription'],
        'premium' => [33, false, 'subscription'],
        'team' => [40, false, 'subscription'],
        'vip' => [40, false, 'subscription'],
    ]);
});

it('leaves an admin-chosen unlimited or monthly value alone in both directions and inserts a missing row', function (): void {
    setGameSetRow('plus', null, true, 'subscription');
    setGameSetRow('premium', 60, false, 'monthly');
    DB::table('plan_features')
        ->where('plan_id', Plan::query()->where('code', 'team')->value('id'))
        ->where('feature_key', GameSetQuota::FEATURE)
        ->delete();

    $monthly = require database_path('migrations/2026_10_12_200000_set_monthly_game_set_quotas.php');
    $monthly->up();

    expect(seededGameSetRows())->toMatchArray([
        'plus' => [null, true, 'subscription'],
        'premium' => [60, false, 'monthly'],
        'team' => [100, false, 'monthly'],
    ]);

    $monthly->down();

    expect(seededGameSetRows())->toMatchArray([
        'plus' => [null, true, 'subscription'],
        'premium' => [60, false, 'monthly'],
        'team' => [40, false, 'subscription'],
    ]);
});

it('tells gift, free and monthly plans apart when the allowance is spent', function (): void {
    $gift = User::factory()->create();
    monthlySubscription($gift, 'gift');
    spendMonthlyAllowance($gift, 10);

    $this->actingAs($gift)
        ->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))
        ->assertSessionHas('error', __('games.errors.game_set_limit_reached', ['link' => __('games.errors.higher_plan_link')]));

    $plus = User::factory()->create();
    monthlySubscription($plus, 'plus');
    spendMonthlyAllowance($plus, 25);

    $this->actingAs($plus)
        ->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))
        ->assertSessionHas('error', monthlyLimitMessage());
});

it('never promises unlimited sets in the free-limit refusal', function (string $locale, string $unlimited): void {
    expect(mb_strtolower((string) __('games.errors.game_set_limit_reached_scoped', ['link' => __('games.errors.paid_plan_link', [], $locale)], $locale)))
        ->not->toContain($unlimited);
})->with([
    'en' => ['en', 'unlimited'],
    'uz' => ['uz', 'cheksiz'],
    'ru' => ['ru', 'без ограничений'],
    'de' => ['de', 'unbegrenzt'],
    'es' => ['es', 'ilimitad'],
]);

it('shows each plan its monthly game-set allowance on the dashboard', function (string $planCode, string $label): void {
    $user = User::factory()->create();
    monthlySubscription($user, $planCode);

    $this->actingAs($user)
        ->get('/uz/dashboard')
        ->assertOk()
        ->assertSee($label);
})->with([
    'plus' => ['plus', "O'yin to'plami: 25 / oy"],
    'premium' => ['premium', "O'yin to'plami: 100 / oy"],
    'vip' => ['vip', "Cheksiz o'yin to'plami"],
]);

it('refuses a creation politely while another one of the same account holds the lock', function (string $path): void {
    $user = User::factory()->create();
    monthlySubscription($user, 'premium');
    Sleep::fake(syncWithCarbon: true);
    $held = Cache::lock('game-set-create:'.$user->getKey(), 30);
    $held->get();

    $payload = $path === '/uz/games'
        ? GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR)
        : quotaLockQuizPayload();

    $this->actingAs($user)
        ->post($path, $payload)
        ->assertRedirect()
        ->assertSessionHas('error', __('games.errors.game_set_busy'));

    expect(ContentSet::query()->where('owner_id', $user->getKey())->count())->toBe(0)
        ->and(App\Models\OnlineQuizSubject::query()->where('user_id', $user->getKey())->count())->toBe(0)
        ->and(FeatureUsage::query()->where('user_id', $user->getKey())->sum('used_count'))->toEqual(0);
})->with([
    'game set' => ['/uz/games'],
    'quiz subject' => ['/uz/games/online-quiz/subjects'],
]);

it('publishes each paid plan monthly game-set quota from config on the offer page and its snapshot', function (string $locale, string $fragment): void {
    config()->set('plans.game_set_monthly_quotas.premium', 120);

    $content = (string) $this->get(route('legal.offer', ['locale' => $locale]))->assertOk()->getContent();
    $snapshot = app(App\Services\Legal\LegalDocumentRenderer::class)->render('offer', $locale);

    expect($content)->toContain(e($fragment))
        ->and($snapshot['sections'][3]['body'])->toContain($fragment);
})->with([
    'en' => ['en', '25 per month on Plus, 120 per month on Premium and 100 per month on Team'],
    'uz' => ['uz', 'Plus tarifida oyiga 25 ta, Premium tarifida oyiga 120 ta, Team tarifida oyiga 100 ta'],
    'ru' => ['ru', 'в тарифе Plus — 25 в месяц, в тарифе Premium — 120 в месяц, в тарифе Team — 100 в месяц'],
    'de' => ['de', '25 pro Monat bei Plus, 120 pro Monat bei Premium und 100 pro Monat bei Team'],
    'es' => ['es', '25 al mes en Plus, 120 al mes en Premium y 100 al mes en Team'],
]);

it('keeps the sealed offer text unchanged when an admin edits a plan row', function (): void {
    $renderer = app(App\Services\Legal\LegalDocumentRenderer::class);
    $before = $renderer->render('offer', 'uz');

    setGameSetRow('plus', 40, false, 'monthly');
    setGameSetRow('team', null, true, 'subscription');

    expect($renderer->render('offer', 'uz'))->toBe($before);
});

function quotaLockQuizPayload(): array
{
    $payload = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR);

    return [
        'name' => 'Navbatdagi viktorina',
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
