<?php

use App\Enums\SubscriptionStatus;
use App\Models\FeatureCredit;
use App\Models\FeatureUsage;
use App\Models\PaymentMethod;
use App\Models\PaymentProvider;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Games\GameContentService;
use App\Services\Games\GameSetQuota;
use App\Services\Materials\MaterialUsageService;
use App\Services\Materials\PresentationAllowance;
use App\Services\Support\Ai\AiSupportPlanQuery;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Feature\Billing\SubscriptionQueueTestSupport;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class, SubscriptionQueueTestSupport::class);

beforeEach(function (): void {
    $this->bootQueueScenario();
    $this->seed(EducationSeeder::class);
    config()->set('plans.game_set_enforced', true);
    config()->set('edugames.payments.click.merchant_id', 'merchant-1');
    PaymentProvider::query()->updateOrCreate(['code' => 'click'], ['name' => 'Click', 'is_active' => true]);
});

function windowRow(User $user, string $planCode, string $start, ?string $end, array $extra = []): Subscription
{
    return Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', $planCode)->firstOrFail()->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => $start,
        'ends_at' => $end,
        'current_period_starts_at' => $start,
        'current_period_ends_at' => $end,
        ...$extra,
    ]);
}

function windowAt(Subscription $row, string $at): string
{
    test()->travelTo(Carbon::parse($at));
    $feature = $row->plan->features->firstWhere('feature_key', GameSetQuota::FEATURE);

    expect($feature->period)->toBe('monthly');

    return app(MaterialUsageService::class)->anchorFor($row, $feature)->toDateTimeString();
}

function resetAt(Subscription $row, string $at): ?string
{
    test()->travelTo(Carbon::parse($at));

    return app(MaterialUsageService::class)->monthlyResetAt($row)?->toDateTimeString();
}

function windowSnapshot(User $user): array
{
    $user->unsetRelation('activeSubscription');

    return app(GameSetQuota::class)->snapshot($user, GameContentService::GAME_TUG_OF_WAR);
}

function spendWindow(User $user, string $featureKey, int $used): void
{
    app(MaterialUsageService::class)->consume($user, $featureKey);
    FeatureUsage::query()->where('user_id', $user->getKey())->where('feature_key', $featureKey)->latest('id')->firstOrFail()->forceFill(['used_count' => $used])->save();
}

function buyPlan(User $user, string $planCode): Subscription
{
    $intent = app(CheckoutService::class)->createIntent($user, $planCode, 'click', null)['intent'];
    app(CheckoutService::class)->confirmPaid($intent, 'charge-'.$intent->public_id, []);
    $user->unsetRelation('activeSubscription');

    return Subscription::query()->with('plan.features')->findOrFail($intent->fresh()->subscription_id);
}

it('opens a month only while half a month of the paid period is ahead of it', function (string $start, string $end, array $windows): void {
    $row = windowRow(User::factory()->create(), 'premium', $start, $end);

    expect(windowAt($row, $start))->toBe($windows[0]);

    foreach ($windows as $index => $opensAt) {
        $next = $windows[$index + 1] ?? $end;

        expect(windowAt($row, $opensAt))->toBe($opensAt)
            ->and(resetAt($row, $opensAt))->toBe($next)
            ->and(windowAt($row, Carbon::parse($next)->subSecond()->toDateTimeString()))->toBe($opensAt);
    }

    expect(windowAt($row, $end))->toBe($windows[array_key_last($windows)]);
})->with([
    'one month from 31 january' => ['2027-01-31 10:00:00', '2027-03-03 10:00:00', ['2027-01-31 10:00:00']],
    'that month renewed in time' => ['2027-01-31 10:00:00', '2027-04-03 10:00:00', ['2027-01-31 10:00:00', '2027-02-28 10:00:00']],
    'a month renewed two days late' => ['2027-01-15 10:00:00', '2027-03-17 10:00:00', ['2027-01-15 10:00:00', '2027-02-15 10:00:00']],
    'three months from 31 january' => ['2027-01-31 10:00:00', '2027-05-01 10:00:00', ['2027-01-31 10:00:00', '2027-02-28 10:00:00', '2027-03-31 10:00:00']],
    'twelve months from 31 january' => ['2027-01-31 10:00:00', '2028-01-31 10:00:00', [
        '2027-01-31 10:00:00', '2027-02-28 10:00:00', '2027-03-31 10:00:00', '2027-04-30 10:00:00',
        '2027-05-31 10:00:00', '2027-06-30 10:00:00', '2027-07-31 10:00:00', '2027-08-31 10:00:00',
        '2027-09-30 10:00:00', '2027-10-31 10:00:00', '2027-11-30 10:00:00', '2027-12-31 10:00:00',
    ]],
    'a grant of 90 days' => ['2027-03-01 10:00:00', '2027-05-30 10:00:00', ['2027-03-01 10:00:00', '2027-04-01 10:00:00', '2027-05-01 10:00:00']],
    'a grant of 360 days' => ['2027-03-01 10:00:00', '2028-02-24 10:00:00', [
        '2027-03-01 10:00:00', '2027-04-01 10:00:00', '2027-05-01 10:00:00', '2027-06-01 10:00:00',
        '2027-07-01 10:00:00', '2027-08-01 10:00:00', '2027-09-01 10:00:00', '2027-10-01 10:00:00',
        '2027-11-01 10:00:00', '2027-12-01 10:00:00', '2028-01-01 10:00:00', '2028-02-01 10:00:00',
    ]],
    'three queued months moved to 1 march' => ['2027-03-01 10:00:00', '2027-05-29 10:00:00', ['2027-03-01 10:00:00', '2027-04-01 10:00:00', '2027-05-01 10:00:00']],
    'a seat taken 15 days into a yearly licence' => ['2027-01-25 10:00:00', '2028-01-10 10:00:00', [
        '2027-01-25 10:00:00', '2027-02-25 10:00:00', '2027-03-25 10:00:00', '2027-04-25 10:00:00',
        '2027-05-25 10:00:00', '2027-06-25 10:00:00', '2027-07-25 10:00:00', '2027-08-25 10:00:00',
        '2027-09-25 10:00:00', '2027-10-25 10:00:00', '2027-11-25 10:00:00', '2027-12-25 10:00:00',
    ]],
    'a provider period ending five seconds short' => ['2027-01-15 10:00:05', '2027-04-15 10:00:00', ['2027-01-15 10:00:05', '2027-02-15 10:00:05', '2027-03-15 10:00:05']],
    'exactly fifteen days ahead' => ['2027-01-10 10:00:00', '2027-02-25 10:00:00', ['2027-01-10 10:00:00', '2027-02-10 10:00:00']],
    'fifteen days counted from the last day of february' => ['2027-01-31 10:00:00', '2027-03-15 10:00:00', ['2027-01-31 10:00:00', '2027-02-28 10:00:00']],
    'one second less than fifteen days ahead' => ['2027-01-10 10:00:00', '2027-02-25 09:59:59', ['2027-01-10 10:00:00']],
]);

it('keeps the rest of the current allowance while a failed renewal is retried', function (): void {
    $user = User::factory()->create();
    $method = PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider_id' => PaymentProvider::query()->where('code', 'click')->value('id'),
        'card_token' => 'card-token',
        'status' => 'active',
    ]);
    $row = windowRow($user, 'plus', '2027-01-15 10:00:00', '2027-02-15 10:00:00', ['auto_renew' => true, 'payment_method_id' => $method->getKey()]);
    $this->travelTo(Carbon::parse('2027-02-14 10:00:00'));
    spendWindow($user, GameSetQuota::FEATURE, 20);

    $this->travelTo(Carbon::parse('2027-02-16 10:00:00'));

    expect($user->activeSubscription()->first()?->is($row))->toBeTrue()
        ->and(windowSnapshot($user))->toMatchArray(['used' => 20, 'remaining' => 5, 'allowed' => true]);

    spendWindow($user, GameSetQuota::FEATURE, 25);

    expect(windowSnapshot($user))->toMatchArray(['used' => 25, 'remaining' => 0, 'allowed' => false])
        ->and(FeatureUsage::query()->where('user_id', $user->getKey())->count())->toBe(1);
});

it('opens the waiting month as soon as the next period is paid', function (): void {
    $user = User::factory()->create();
    $this->travelTo(Carbon::parse('2027-01-31 10:00:00'));
    $row = buyPlan($user, 'plus');

    expect($row->current_period_ends_at->toDateTimeString())->toBe('2027-03-03 10:00:00');

    $this->travelTo(Carbon::parse('2027-02-20 10:00:00'));
    spendWindow($user, GameSetQuota::FEATURE, 25);
    $this->travelTo(Carbon::parse('2027-03-01 10:00:00'));

    expect(windowSnapshot($user))->toMatchArray(['used' => 25, 'allowed' => false]);

    $renewed = buyPlan($user, 'plus');

    expect($renewed->is($row))->toBeTrue()
        ->and($renewed->current_period_ends_at->toDateTimeString())->toBe('2027-04-03 10:00:00')
        ->and(windowSnapshot($user))->toMatchArray(['used' => 0, 'remaining' => 25, 'allowed' => true])
        ->and(windowAt($renewed, '2027-03-01 10:00:00'))->toBe('2027-02-28 10:00:00')
        ->and(windowAt($renewed, '2027-03-31 10:00:00'))->toBe('2027-02-28 10:00:00');
});

it('opens the next month on its normal day after an early renewal and a second purchase', function (): void {
    $user = User::factory()->create();
    $this->travelTo(Carbon::parse('2027-01-31 10:00:00'));
    buyPlan($user, 'plus');
    $this->travelTo(Carbon::parse('2027-02-10 10:00:00'));
    $row = buyPlan($user, 'plus');
    spendWindow($user, GameSetQuota::FEATURE, 25);

    expect(resetAt($row, '2027-02-10 10:00:00'))->toBe('2027-02-28 10:00:00')
        ->and(windowAt($row, '2027-02-28 09:59:59'))->toBe('2027-01-31 10:00:00')
        ->and(windowSnapshot($user))->toMatchArray(['used' => 25, 'allowed' => false])
        ->and(windowAt($row, '2027-02-28 10:00:00'))->toBe('2027-02-28 10:00:00')
        ->and(windowSnapshot($user))->toMatchArray(['used' => 0, 'allowed' => true]);

    $this->travelTo(Carbon::parse('2027-03-10 10:00:00'));
    $row = buyPlan($user, 'plus');

    expect($row->current_period_ends_at->toDateTimeString())->toBe('2027-05-03 10:00:00')
        ->and(windowAt($row, '2027-03-31 09:59:59'))->toBe('2027-02-28 10:00:00')
        ->and(windowAt($row, '2027-03-31 10:00:00'))->toBe('2027-03-31 10:00:00')
        ->and(windowAt($row, '2027-04-30 10:00:00'))->toBe('2027-03-31 10:00:00');
});

it('leaves a month opened before 2027 open to the end of the period', function (): void {
    $user = User::factory()->create();
    $row = windowRow($user, 'plus', '2026-11-29 10:00:00', '2027-01-02 10:00:00');

    expect(windowAt($row, '2026-12-29 10:00:00'))->toBe('2026-12-29 10:00:00')
        ->and(windowAt($row, '2027-01-02 10:00:00'))->toBe('2026-12-29 10:00:00');

    $later = windowRow(User::factory()->create(), 'plus', '2026-12-01 00:00:00', '2027-01-05 00:00:00');

    expect(windowAt($later, '2027-01-01 00:00:00'))->toBe('2026-12-01 00:00:00');
});

it('opens every month of a subscription without an end date', function (): void {
    $row = windowRow(User::factory()->create(), 'premium', '2027-01-31 10:00:00', null);

    expect(windowAt($row, '2027-02-28 10:00:00'))->toBe('2027-02-28 10:00:00')
        ->and(resetAt($row, '2027-02-28 10:00:00'))->toBe('2027-03-31 10:00:00')
        ->and(windowAt($row, '2029-06-30 10:00:00'))->toBe('2029-06-30 10:00:00');
});

it('leaves the free plan, credits and recorded usage as they were', function (): void {
    $free = User::factory()->create();
    $this->travelTo(Carbon::parse('2027-01-31 10:00:00'));
    app(FreeSubscriptionService::class)->ensure($free);
    $row = Subscription::query()->with('plan.features')->where('user_id', $free->getKey())->firstOrFail();

    foreach (['2027-01-31 10:00:00', '2027-02-28 10:00:00'] as $at) {
        $this->travelTo(Carbon::parse($at));

        foreach ($row->plan->features as $feature) {
            expect(app(MaterialUsageService::class)->anchorFor($row, $feature)->toDateTimeString())->toBe('2027-01-31 10:00:00');
        }
    }

    $paid = User::factory()->create();
    windowRow($paid, 'plus', '2027-01-31 10:00:00', '2027-03-03 10:00:00');
    FeatureCredit::query()->create(['user_id' => $paid->getKey(), 'feature_key' => 'game_set', 'credits' => 2, 'consumed' => 0]);
    $this->travelTo(Carbon::parse('2027-02-10 10:00:00'));
    spendWindow($paid, GameSetQuota::FEATURE, 25);
    $recorded = FeatureUsage::query()->where('user_id', $paid->getKey())->sole()->getAttributes();
    $this->travelTo(Carbon::parse('2027-03-01 10:00:00'));
    windowSnapshot($paid);

    expect(FeatureUsage::query()->where('user_id', $paid->getKey())->sole()->getAttributes())->toBe($recorded)
        ->and(app(MaterialUsageService::class)->consume($paid, 'game_set')['allowed'])->toBeTrue()
        ->and((int) FeatureCredit::query()->where('user_id', $paid->getKey())->value('consumed'))->toBe(1);
});

it('says that the limit renews with the plan once no month is left to open', function (string $locale, string $limit, string $allowance, string $refusal): void {
    $user = User::factory()->create();
    windowRow($user, 'plus', '2027-01-31 10:00:00', '2027-03-03 10:00:00');
    $this->travelTo(Carbon::parse('2027-02-10 10:00:00'));
    spendWindow($user, GameSetQuota::FEATURE, 25);
    spendWindow($user, PresentationAllowance::FEATURE, 3);
    $user->unsetRelation('activeSubscription');
    app()->setLocale($locale);

    expect(app(PresentationAllowance::class)->refusal($user)['renewal'])->toBe($allowance)
        ->and(app(AiSupportPlanQuery::class)->allowance($user, 'game_set', null)['resets_at'])->toBeNull();

    $this->actingAs($user)->get('/'.$locale.'/games/create?game=tug-of-war')->assertOk()->assertSee($limit);
    $this->post('/'.$locale.'/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))
        ->assertSessionHas('error', fn (string $error): bool => str_starts_with($error, $refusal));
})->with([
    'en' => ['en', 'The limit renews when the plan is renewed.', 'The allowance renews when the plan is renewed.', 'You have used every game set in your plan.'],
    'uz' => ['uz', 'Limit tarif uzaytirilganda yangilanadi.', 'Chegara tarif uzaytirilganda yangilanadi.', "Tarifingizdagi o'yin to'plamlari limiti tugadi."],
    'ru' => ['ru', 'Лимит обновится после продления тарифа.', 'Лимит обновится после продления тарифа.', 'Наборы игр вашего тарифа закончились.'],
    'de' => ['de', 'Das Limit wird erneuert, sobald der Tarif verlängert wird.', 'Das Kontingent erneuert sich, sobald der Tarif verlängert wird.', 'Die Spiel-Sets Ihres Tarifs sind aufgebraucht.'],
    'es' => ['es', 'El límite se renueva cuando se renueva el plan.', 'El límite se renueva cuando se renueva el plan.', 'Has agotado los conjuntos de juegos de tu plan.'],
]);

it('names the day the next month opens while one is left', function (): void {
    $user = User::factory()->create();
    windowRow($user, 'plus', '2027-01-31 10:00:00', '2027-04-03 10:00:00');
    $this->travelTo(Carbon::parse('2027-02-10 10:00:00'));
    spendWindow($user, GameSetQuota::FEATURE, 25);
    spendWindow($user, PresentationAllowance::FEATURE, 3);
    $user->unsetRelation('activeSubscription');
    app()->setLocale('uz');

    expect(app(PresentationAllowance::class)->refusal($user)['renewal'])->toBe('Chegara 28.02.2027 sanasida yangilanadi.')
        ->and(app(AiSupportPlanQuery::class)->allowance($user, 'game_set', null)['resets_at'])->toBe('2027-02-28');

    $this->actingAs($user)->get('/uz/games/create?game=tug-of-war')->assertOk()->assertSee('Limit 28.02.2027 kuni yangilanadi.');
    $this->post('/uz/games', GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR))
        ->assertSessionHas('error', fn (string $error): bool => str_starts_with($error, "Bu oydagi o'yin to'plamlari limiti tugadi."));
});
