<?php

use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

/**
 * O-141: offer §4 promises a failed saved-card renewal "is retried up to three times; if none
 * succeeds, the plan ends". The retries run on the daily sweeps after the period end, so the paid
 * plan keeps its access while auto-renew is still armed and the last retry has not run — and not a
 * day longer, nor once the failure ceiling has switched auto-renew off.
 */
function retryingSubscription(User $user, Carbon $endedAt, bool $autoRenew = true, int $failures = 1): Subscription
{
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $card = PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-GRACE',
        'card_number_masked' => '**** **** **** 4321',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => now(),
    ]);

    return Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $endedAt->copy()->subMonth(),
        'ends_at' => $endedAt,
        'current_period_starts_at' => $endedAt->copy()->subMonth(),
        'current_period_ends_at' => $endedAt,
        'auto_renew' => $autoRenew,
        'auto_renew_failures' => $failures,
        'payment_method_id' => $card->getKey(),
        'renewal_amount_minor' => (int) $plan->price_minor,
    ]);
}

it('keeps a saved-card plan while its renewal retries are still running', function (int $daysAgo, bool $autoRenew, bool $keeps): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create();
    $row = retryingSubscription($user, $now->copy()->subDays($daysAgo)->subHour(), $autoRenew);

    $active = $user->fresh()->activeSubscription;
    $resumed = app(FreeSubscriptionService::class)->ensure($user->fresh());

    expect($active?->getKey() === $row->getKey())->toBe($keeps)
        ->and($resumed === null)->toBe($keeps);
})->with([
    'a day after the period end, retries left' => [1, true, true],
    'past the last retry' => [4, true, false],
    'failure ceiling reached' => [1, false, false],
]);

it('treats a plan in its retry grace as the current plan at checkout, for the free sweep and for a seat', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create();
    retryingSubscription($user, $now->copy()->subDay());

    $quote = app(App\Services\Billing\CheckoutService::class)
        ->quote(Plan::query()->where('code', 'plus')->firstOrFail(), $user, null, 'paynet');

    $this->artisan('subscriptions:ensure-free')->assertExitCode(0);

    $organization = Tests\Feature\Organizations\OrganizationTestSupport::organization();
    Tests\Feature\Organizations\OrganizationTestSupport::licence($organization, 2);
    $member = app(App\Services\Organizations\SeatService::class)
        ->activate(Tests\Feature\Organizations\OrganizationTestSupport::member($organization, $user));

    expect($quote['change_type'])->toBe('renewal')
        ->and(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and(App\Enums\SeatStatus::normalize($member->seat_status))->toBe(App\Enums\SeatStatus::PendingPersonalExpiry);
});

/**
 * A buyer who pays for the same plan by hand while its retries run renews that row; opening a
 * second one would leave the first armed, and the next sweep would charge the card for it again.
 */
it('renews the row in its retry grace when the buyer pays by hand', function (): void {
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create();
    $row = retryingSubscription($user, $now->copy()->subDay());
    $plus = Plan::query()->where('code', 'plus')->firstOrFail();
    $provider = App\Models\PaymentProvider::query()->firstOrCreate(['code' => 'paynet'], ['name' => 'Paynet', 'is_active' => true]);

    $intent = App\Models\PaymentIntent::query()->create([
        'public_id' => (string) Illuminate\Support\Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plus->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => (int) $plus->price_minor,
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => ['change_type' => 'renewal'],
        'expires_at' => $now->copy()->addHour(),
    ]);

    app(App\Services\Billing\CheckoutService::class)->confirmPaid($intent, 'ext-grace-hand', []);

    expect(Subscription::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and($row->fresh()->current_period_ends_at->greaterThan($now))->toBeTrue();
});

it('names the failed renewal in the sidebar while the grace runs and the card will be charged again', function (bool $recurring): void {
    config([
        'edugames.payments.click.recurring_enabled' => $recurring,
        'edugames.payments.click.service_id' => '12345',
        'edugames.payments.click.merchant_user_id' => 'muid',
        'edugames.payments.click.secret_key' => 'secret-key',
        'edugames.payments.click.card_api_url' => 'https://api.click.uz/v2/merchant/',
    ]);
    $user = User::factory()->create(['locale' => 'uz']);
    retryingSubscription($user, now()->subDay());

    $html = $this->actingAs($user->fresh())->get('/uz/dashboard')->assertOk()->getContent();
    $start = (int) strpos($html, 'data-sidebar-subscription');
    $card = substr($html, $start, (int) strpos($html, '</aside>', $start) - $start);

    expect(str_contains($card, e(__('billing.statuses.past_due', [], 'uz'))))->toBe($recurring)
        ->and(str_contains($card, e(__('billing.renew_subscription', [], 'uz'))))->toBe(! $recurring)
        ->and($card)->not->toContain(e(__('billing.cards.auto_renew_active', [], 'uz')))
        ->and($card)->not->toContain(e(__('billing.statuses.expired', [], 'uz')));
})->with(['recurring on' => [true], 'recurring off' => [false]]);
