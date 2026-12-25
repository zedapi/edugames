<?php

use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Models\AdminAuditLog;
use App\Enums\PaymentStatus;
use App\Mail\Billing\PaymentFailedMail;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentMethod;
use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\PlanPriceCampaign;
use App\Models\PlanPriceCampaignHold;
use App\Models\PremiumOffer;
use App\Models\PremiumOfferCampaign;
use App\Models\PromoCode;
use App\Models\PromoCodeRedemption;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserAuditLog;
use App\Models\WebhookEvent;
use App\Services\Billing\BillingInvariantMonitor;
use App\Services\Billing\CheckoutService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Livewire\Livewire;
use App\Services\Billing\PlanPriceCampaignService;
use App\Services\Billing\PremiumOfferCheckoutContext;
use App\Support\Money;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Exceptions;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Sleep;
use Illuminate\Testing\TestResponse;
use Tests\Feature\Billing\RowLockQueryLog;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));
    $this->seed(PlansSeeder::class);
    Queue::fake();
    publishLegalArchive();
    config([
        'edugames.payments.click.recurring_enabled' => true,
        'edugames.payments.click.recurring_user_ids' => '',
        'edugames.payments.click.service_id' => '12345',
        'edugames.payments.click.merchant_id' => 'm-1',
        'edugames.payments.click.merchant_user_id' => 'muid',
        'edugames.payments.click.secret_key' => 'secret-key',
        'edugames.payments.click.allowed_ips' => [],
        'edugames.payments.click.card_api_url' => 'https://api.click.uz/v2/merchant/',
        'edugames.payments.click.recurring_max_failures' => 3,
        'edugames.payments.click.recurring_renew_before_days' => 1,
    ]);
    PaymentProvider::query()->updateOrCreate(['code' => 'click'], ['name' => 'Click', 'is_active' => true]);
    PaymentProvider::query()->updateOrCreate(['code' => 'click_card'], ['name' => 'Click Card', 'is_active' => true]);
    $this->buyer = User::factory()->create(['email_verified_at' => now()]);
});

/**
 * @param  array<string, mixed>|Closure  $payment
 */
function savedCardGateway(array|Closure $payment, ?Closure $status = null): void
{
    Http::fake([
        '*card_token/payment' => $payment instanceof Closure ? $payment : Http::response($payment),
        '*payment/status*' => $status ?? clickAnswer(errorCode: -44, errorNote: 'Not found'),
        '*' => Http::response(['error_code' => 0]),
    ]);
}

function savedCardAnswer(int $paymentStatus): Closure
{
    $paymentId = 5345;

    return function () use (&$paymentId, $paymentStatus) {
        return Http::response(['error_code' => 0, 'payment_id' => ++$paymentId, 'payment_status' => $paymentStatus]);
    };
}

function savedCardOf(User $user): PaymentMethod
{
    return PaymentMethod::query()->firstOrCreate(['user_id' => $user->getKey(), 'provider' => 'click_card'], [
        'card_token' => 'TOK-SAVED',
        'card_number_masked' => '860012******1234',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => now(),
    ]);
}

function payWithSavedCard(User $user, string $plan = 'premium', array $extra = []): TestResponse
{
    return test()->actingAs($user)->postJson(route('checkout.card.verify', ['locale' => 'uz']), [
        'method_id' => savedCardOf($user)->getKey(),
        'sms_code' => '12345',
        'plan_code' => $plan,
        ...$extra,
    ]);
}

function savedCardPaymentRequests(): int
{
    return Http::recorded(fn ($request) => str_contains($request->url(), 'card_token/payment'))->count();
}

function savedCardOrders(User $user): Illuminate\Support\Collection
{
    return PaymentIntent::query()->with(['payment', 'provider'])->where('user_id', $user->getKey())->orderBy('id')->get();
}

function chargedAuditRows(User $user): int
{
    return UserAuditLog::query()->where('user_id', $user->getKey())->where('action', 'billing.card_payment.charged')->count();
}

function clickCallback(PaymentIntent $intent, int $action, array $extra = []): TestResponse
{
    $payload = [
        'click_trans_id' => 40077,
        'service_id' => '12345',
        'click_paydoc_id' => 5346,
        'merchant_trans_id' => $intent->public_id,
        'amount' => Money::major((int) $intent->amount_minor),
        'action' => $action,
        'error' => 0,
        'sign_time' => (string) now()->timestamp,
        ...$extra,
    ];
    $payload['sign_string'] = signClickWebhook($payload, 'secret-key', $action === 1);

    return test()->postJson('/payments/click/webhook', $payload);
}

function clickPrepares(PaymentIntent $intent, array $extra = []): int
{
    return (int) clickCallback($intent, 0, $extra)->assertOk()->assertJsonPath('error', 0)->json('merchant_prepare_id');
}

function clickCompletesWith(PaymentIntent $intent, int $prepareId, int $error, array $extra = []): TestResponse
{
    return clickCallback($intent, 1, ['merchant_prepare_id' => $prepareId, 'error' => $error, ...$extra])->assertOk();
}

function chargedIntent(Illuminate\Http\Client\Request $request): PaymentIntent
{
    return PaymentIntent::query()->where('public_id', $request['transaction_parameter'])->sole();
}

function failureNotices(User $user): int
{
    return Notification::query()
        ->where('message_key', 'notifications.billing.payment_failed_message')
        ->whereIn('id', NotificationRecipient::query()->where('user_id', $user->getKey())->select('notification_id'))
        ->count();
}

function savedCardPromo(): PromoCode
{
    return PromoCode::query()->create(['code' => 'TENOFF', 'type' => 'percent', 'value_minor' => 1000, 'currency' => 'UZS', 'max_uses' => 5, 'per_user_limit' => 1, 'is_active' => true]);
}

function savedCardOffer(User $user): PremiumOffer
{
    $planId = Plan::query()->where('code', 'vip')->value('id');

    return PremiumOffer::query()->create([
        'public_id' => str_repeat('c', 24),
        'user_id' => $user->getKey(),
        'campaign_id' => PremiumOfferCampaign::query()->create(['key' => 'ladder', 'plan_id' => $planId, 'is_active' => true, 'rollout_percentage' => 100, 'granted_cap' => 10, 'offer_lifetime_hours' => 72, 'stage_gap_days' => 7, 'cooldown_days' => 30, 'min_charge_minor' => 1_000_000])->getKey(),
        'plan_id' => $planId,
        'promo_code_id' => savedCardPromo()->getKey(),
        'status' => PremiumOffer::STATUS_CLICKED,
        'stage' => 1,
        'discount_bps' => 3000,
        'granted_at' => now(),
        'expires_at' => now()->addDay(),
    ]);
}

it('answers a second submission that arrives while the first is at the provider without charging', function (): void {
    Sleep::fake(syncWithCarbon: true);
    $second = null;
    $answer = savedCardAnswer(2);
    savedCardGateway(function () use (&$second, $answer) {
        $second ??= payWithSavedCard($this->buyer);

        return $answer();
    });

    payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'paid');

    $second->assertStatus(422)
        ->assertJsonPath('errors.payment_method.0.message', __('billing.errors.card_payment_in_progress', [], 'uz'));
    expect(savedCardPaymentRequests())->toBe(1)
        ->and(savedCardOrders($this->buyer))->toHaveCount(1);
});

it('keeps the purchase lock for longer than the provider may take to answer', function (): void {
    Sleep::fake(syncWithCarbon: true);
    $second = null;
    $answer = savedCardAnswer(2);
    savedCardGateway(function () use (&$second, $answer) {
        $this->travel(41)->seconds();
        $second ??= payWithSavedCard($this->buyer);

        return $answer();
    });

    payWithSavedCard($this->buyer)->assertOk();

    $second->assertStatus(422);
    expect(savedCardPaymentRequests())->toBe(1);
});

it('returns the held order to a repeated submission and sends no payment request', function (): void {
    savedCardGateway(savedCardAnswer(1));
    payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'pending');
    $order = savedCardOrders($this->buyer)->sole();

    $this->travel(30)->minutes();
    $repeat = payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'pending');

    expect($repeat->json('redirect_url'))->toContain($order->public_id)
        ->and(savedCardPaymentRequests())->toBe(1)
        ->and(savedCardOrders($this->buyer))->toHaveCount(1)
        ->and(chargedAuditRows($this->buyer))->toBe(1);
});

it('returns the order that was just paid even though the first purchase changed the quote', function (): void {
    savedCardGateway(savedCardAnswer(2));
    $checkout = app(CheckoutService::class);
    $plus = $checkout->createIntent($this->buyer, 'plus', 'click', null)['intent']->fresh();
    $checkout->confirmPaid($plus, 'charge-plus', []);
    $this->travel(5)->days();
    $quoted = fn (): int => (int) app(CheckoutService::class)->quote(Plan::query()->where('code', 'premium')->firstOrFail(), $this->buyer->fresh(), null, 'click_card', true)['amount_after_minor'];
    $shown = $quoted();

    payWithSavedCard($this->buyer, extra: ['expected_amount_minor' => $shown])->assertOk()->assertJsonPath('status', 'paid');
    $order = savedCardOrders($this->buyer)->last();
    expect($quoted())->not->toBe($shown);

    $this->travel(9)->minutes();
    $repeat = payWithSavedCard($this->buyer, extra: ['expected_amount_minor' => $shown])->assertOk()->assertJsonPath('status', 'paid');

    expect($repeat->json('redirect_url'))->toContain($order->public_id)
        ->and(savedCardPaymentRequests())->toBe(1)
        ->and(savedCardOrders($this->buyer))->toHaveCount(2)
        ->and(chargedAuditRows($this->buyer))->toBe(1);
});

it('charges a submission that is a new purchase', function (string $second, int $minutes, ?Closure $between): void {
    savedCardGateway(savedCardAnswer(2));
    payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'paid');

    $this->travel($minutes)->minutes();
    $between?->call($this);
    payWithSavedCard($this->buyer, $second)->assertOk()->assertJsonPath('status', 'paid');

    expect(savedCardPaymentRequests())->toBe(2)
        ->and(chargedAuditRows($this->buyer))->toBe(2);
})->with([
    'another plan at once' => ['vip', 0, null],
    'the same plan eleven minutes later' => ['premium', 11, null],
    'the same plan after the first was refunded' => ['premium', 1, fn () => Payment::query()->where('user_id', $this->buyer->getKey())->update(['status' => PaymentStatus::Refunded->value])],
]);

it('charges again once the held order is past its own deadline', function (): void {
    savedCardGateway(savedCardAnswer(1));
    payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'pending');

    $this->travel(71)->hours();
    $this->artisan('billing:expire-pending')->assertExitCode(0);
    payWithSavedCard($this->buyer)->assertOk();
    expect(savedCardPaymentRequests())->toBe(1);

    $this->travel(2)->hours();
    $this->artisan('billing:expire-pending')->assertExitCode(0);
    payWithSavedCard($this->buyer)->assertOk();

    expect(savedCardPaymentRequests())->toBe(2);
});

it('does not answer a purchase with a renewal of the same plan', function (string $status): void {
    savedCardGateway(savedCardAnswer(1));
    payWithSavedCard($this->buyer)->assertOk();
    $renewal = savedCardOrders($this->buyer)->sole();
    $renewal->forceFill(['status' => $status, 'confirmed_at' => now(), 'metadata' => [...$renewal->metadata, 'renewal_origin' => true]])->save();
    $renewal->payment->forceFill(['status' => $status])->save();

    payWithSavedCard($this->buyer)->assertOk();

    expect(savedCardPaymentRequests())->toBe(2)
        ->and(savedCardOrders($this->buyer))->toHaveCount(2);
})->with(['held' => 'pending', 'paid' => 'paid']);

it('does not answer one buyer with the order of another', function (): void {
    savedCardGateway(savedCardAnswer(1));
    payWithSavedCard($this->buyer)->assertOk();
    $other = User::factory()->create(['email_verified_at' => now()]);

    payWithSavedCard($other)->assertOk();

    expect(savedCardPaymentRequests())->toBe(2)
        ->and(savedCardOrders($other))->toHaveCount(1);
});

it('charges the card after the same plan was just paid on another rail', function (): void {
    savedCardGateway(savedCardAnswer(2));
    $checkout = app(CheckoutService::class);
    $checkout->confirmPaid($checkout->createIntent($this->buyer, 'premium', 'click', null)['intent']->fresh(), 'charge-premium', []);

    payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'paid');

    expect(savedCardPaymentRequests())->toBe(1)
        ->and(chargedAuditRows($this->buyer))->toBe(1);
});

it('links no offer to an order that existed before it', function (): void {
    savedCardGateway(savedCardAnswer(1));
    payWithSavedCard($this->buyer, 'vip')->assertOk()->assertJsonPath('status', 'pending');
    $offer = savedCardOffer($this->buyer);

    $this->withSession([PremiumOfferCheckoutContext::SESSION_KEY => $offer->getKey()]);
    payWithSavedCard($this->buyer, 'vip')->assertOk()->assertJsonPath('status', 'pending');

    expect($offer->fresh()->payment_intent_id)->toBeNull()
        ->and($offer->fresh()->status)->toBe(PremiumOffer::STATUS_CLICKED)
        ->and(savedCardPaymentRequests())->toBe(1);
});

it('answers a taken charge it could not record as pending, reports it and never charges it twice', function (): void {
    Exceptions::fake();
    savedCardGateway(savedCardAnswer(2), clickAnswer(5346, 2));
    $unavailable = true;
    Subscription::creating(function () use (&$unavailable): void {
        throw_if($unavailable, new RuntimeException('activation store unavailable'));
    });

    payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'pending');
    payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'pending');

    Exceptions::assertReported(fn (RuntimeException $exception): bool => $exception->getMessage() === 'activation store unavailable');
    expect(savedCardPaymentRequests())->toBe(1);

    $unavailable = false;
    $this->travel(3)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect(savedCardOrders($this->buyer)->sole()->status)->toBe('paid');
});

it('lets a failure of an order nobody was charged for surface', function (): void {
    savedCardGateway(function () {
        throw new LogicException('not reached');
    });
    $promo = PromoCode::query()->create(['code' => 'WHOLE', 'type' => 'percent', 'value_minor' => 10_000, 'currency' => 'UZS', 'per_user_limit' => 1, 'is_active' => true]);
    Subscription::creating(fn () => throw new RuntimeException('activation store unavailable'));

    payWithSavedCard($this->buyer, extra: ['promo_code' => $promo->code])->assertStatus(500);

    expect(savedCardPaymentRequests())->toBe(0);
});

dataset('direct answers to a cancelled charge', [
    'refused' => [fn () => Http::response(['error_code' => -5017, 'error_note' => 'Declined'])],
    'still processing' => [fn () => Http::response(['error_code' => 0, 'payment_id' => 5346, 'payment_status' => 1])],
    'no answer' => [fn () => throw new ConnectionException('timed out')],
]);

it('refuses the buyer and frees everything the order held when the provider cancels it during the charge', function (Closure $answer): void {
    Mail::fake();
    $promo = savedCardPromo();
    $reserved = null;
    savedCardGateway(function ($request) use ($answer, $promo, &$reserved) {
        $intent = chargedIntent($request);
        $reserved = $promo->fresh()->uses_count;
        clickCompletesWith($intent, clickPrepares($intent), -5017)->assertJsonPath('error', -9);

        return $answer();
    });

    payWithSavedCard($this->buyer, extra: ['promo_code' => 'TENOFF'])
        ->assertStatus(422)
        ->assertJsonStructure(['errors' => ['payment_method']]);

    $order = savedCardOrders($this->buyer)->sole();

    expect($reserved)->toBe(1)
        ->and($order->status)->toBe('cancelled')
        ->and($order->payment->status)->toBe(PaymentStatus::Cancelled)
        ->and((bool) data_get($order->metadata, 'charge_pending'))->toBeFalse()
        ->and($promo->fresh()->uses_count)->toBe(0)
        ->and(PromoCodeRedemption::query()->count())->toBe(0)
        ->and(failureNotices($this->buyer))->toBe(1)
        ->and(chargedAuditRows($this->buyer))->toBe(0);
    Mail::assertQueuedCount(1);
    Mail::assertQueued(PaymentFailedMail::class);

    $this->travel(40)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'payment/status'));
})->with('direct answers to a cancelled charge');

it('keeps an offer open when the provider cancels its charge', function (): void {
    savedCardGateway(function ($request) {
        $intent = chargedIntent($request);
        clickCompletesWith($intent, clickPrepares($intent), -5017);

        return Http::response(['error_code' => -5017]);
    });
    $offer = savedCardOffer($this->buyer);
    $this->withSession([PremiumOfferCheckoutContext::SESSION_KEY => $offer->getKey()]);

    payWithSavedCard($this->buyer, 'vip')->assertStatus(422);

    expect((int) data_get(savedCardOrders($this->buyer)->sole()->metadata, 'promo.id'))->toBe((int) $offer->promo_code_id)
        ->and(app(App\Services\Billing\PremiumOfferService::class)->conflictFree($offer->fresh()))->toBeTrue()
        ->and($offer->fresh()->status)->toBe(PremiumOffer::STATUS_CLICKED);
});

it('ends a held order once when the provider cancels it later, however often it says so', function (): void {
    Mail::fake();
    $promo = savedCardPromo();
    $prepareId = null;
    savedCardGateway(function ($request) use (&$prepareId) {
        $prepareId = clickPrepares(chargedIntent($request));

        return Http::response(['error_code' => 0, 'payment_id' => 5346, 'payment_status' => 1]);
    });
    payWithSavedCard($this->buyer, extra: ['promo_code' => 'TENOFF'])->assertOk()->assertJsonPath('status', 'pending');
    $order = savedCardOrders($this->buyer)->sole();

    foreach (range(1, 2) as $delivery) {
        clickCompletesWith($order, $prepareId, -5017)->assertJsonPath('error', -9);
    }

    expect($order->fresh()->status)->toBe('cancelled')
        ->and(data_get($order->fresh()->metadata, 'charge_pending'))->toBeFalse()
        ->and($promo->fresh()->uses_count)->toBe(0)
        ->and(failureNotices($this->buyer))->toBe(1);
    Mail::assertQueuedCount(1);
});

it('changes nothing when the provider cancels a charge the direct answer already refused', function (): void {
    $promo = savedCardPromo();
    $promo->forceFill(['uses_count' => 2])->save();
    $prepareId = null;
    savedCardGateway(function ($request) use (&$prepareId) {
        $prepareId = clickPrepares(chargedIntent($request));

        return Http::response(['error_code' => -5017]);
    });
    payWithSavedCard($this->buyer, extra: ['promo_code' => 'TENOFF'])->assertStatus(422);
    $order = savedCardOrders($this->buyer)->sole();

    clickCompletesWith($order, $prepareId, -5017)->assertJsonPath('error', -9);

    expect($order->fresh()->status)->toBe('failed')
        ->and($order->payment->fresh()->status)->toBe(PaymentStatus::Failed)
        ->and($promo->fresh()->uses_count)->toBe(2)
        ->and(failureNotices($this->buyer))->toBe(1);
});

it('counts a renewal the provider cancels during the charge as one failed attempt', function (Closure $answer): void {
    savedCardGateway(function ($request) use ($answer) {
        $intent = chargedIntent($request);
        clickCompletesWith($intent, clickPrepares($intent), -5017)->assertJsonPath('error', -9);

        return $answer();
    });
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $subscription = Subscription::query()->create([
        'user_id' => $this->buyer->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->addHours(12),
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addHours(12),
        'auto_renew' => true,
        'payment_method_id' => savedCardOf($this->buyer)->getKey(),
        'renewal_amount_minor' => $plan->price_minor,
    ]);

    $this->artisan('billing:charge-renewals')->expectsOutputToContain('charged: 0, skipped/failed: 1')->assertExitCode(0);
    $subscription->refresh();

    expect(savedCardOrders($this->buyer)->sole()->status)->toBe('cancelled')
        ->and((bool) data_get(savedCardOrders($this->buyer)->sole()->metadata, 'charge_pending'))->toBeFalse()
        ->and($subscription->auto_renew_failures)->toBe(1)
        ->and($subscription->auto_renew)->toBeTrue()
        ->and($subscription->renewal_claimed_period)->toBeNull()
        ->and($subscription->renewal_claimed_at)->toBeNull()
        ->and(failureNotices($this->buyer))->toBe(1);
})->with('direct answers to a cancelled charge');

it('frees the order when a completion is refused because its upgrade credit is gone', function (): void {
    $checkout = app(CheckoutService::class);
    $checkout->confirmPaid($checkout->createIntent($this->buyer, 'plus', 'click', null)['intent']->fresh(), 'charge-plus', []);
    $this->travel(5)->days();
    $rival = $checkout->createIntent($this->buyer->fresh(), 'premium', 'click', null)['intent']->fresh();
    $promo = savedCardPromo();
    savedCardGateway(function ($request) use ($checkout, $rival) {
        $intent = chargedIntent($request);
        $prepareId = clickPrepares($intent);
        $checkout->confirmPaid($rival, 'charge-rival', []);
        clickCompletesWith($intent, $prepareId, 0)->assertJsonPath('error', -9);

        return Http::response(['error_code' => -5017]);
    });

    payWithSavedCard($this->buyer, extra: ['promo_code' => 'TENOFF'])->assertStatus(422);
    $order = savedCardOrders($this->buyer)->last();

    expect($order->provider->code)->toBe('click_card')
        ->and($order->status)->toBe('cancelled')
        ->and($order->payment->status)->toBe(PaymentStatus::Cancelled)
        ->and($promo->fresh()->uses_count)->toBe(0)
        ->and(failureNotices($this->buyer))->toBe(1);
});

it('leaves a cancelled order on the hosted rail as it was', function (): void {
    $order = app(CheckoutService::class)->createIntent($this->buyer, 'premium', 'click', null)['intent']->fresh();

    clickCompletesWith($order, clickPrepares($order, ['merchant_trans_id' => data_get($order->metadata, 'merchant_reference')]), -5017, ['merchant_trans_id' => data_get($order->metadata, 'merchant_reference')])
        ->assertJsonPath('error', -9);

    expect($order->fresh()->status)->toBe('cancelled')
        ->and($order->payment->fresh()->status)->toBe(PaymentStatus::Cancelled)
        ->and(failureNotices($this->buyer))->toBe(0);
});

it('locks a cancelled order in the settlement order and sends the notice after the commit', function (): void {
    $prepareId = null;
    savedCardPromo();
    savedCardGateway(function ($request) use (&$prepareId) {
        $prepareId = clickPrepares(chargedIntent($request));

        return Http::response(['error_code' => 0, 'payment_id' => 5346, 'payment_status' => 1]);
    });
    payWithSavedCard($this->buyer, extra: ['promo_code' => 'TENOFF'])->assertOk();
    $order = savedCardOrders($this->buyer)->sole();
    $order->forceFill(['metadata' => [...$order->metadata, 'renewal_origin' => true, 'renewal_subscription_id' => 1]])->save();
    $baseline = DB::transactionLevel();
    $noticeLevels = [];
    DB::listen(function ($query) use (&$noticeLevels): void {
        if (str_starts_with($query->sql, 'insert into "notifications"')) {
            $noticeLevels[] = DB::transactionLevel();
        }
    });

    $statements = RowLockQueryLog::capture(fn () => clickCompletesWith($order, $prepareId, -5017));
    $tables = collect(RowLockQueryLog::locked($statements))
        ->map(fn (string $sql): string => preg_match('/from "([a-z_]+)"/', $sql, $match) === 1 ? $match[1] : $sql)
        ->unique()
        ->values()
        ->all();

    expect($tables)->toBe(['payment_transactions', 'payments', 'payment_intents', 'subscriptions', 'promo_codes'])
        ->and($noticeLevels)->toBe([$baseline]);
});

it('locks the payment before the order when the direct answer ends or holds a purchase', function (int $paymentStatus, string $status): void {
    savedCardGateway(savedCardAnswer($paymentStatus));

    $statements = RowLockQueryLog::capture(fn () => payWithSavedCard($this->buyer));
    $tables = collect(RowLockQueryLog::locked($statements))
        ->map(fn (string $sql): string => preg_match('/from "(payments|payment_intents)"/', $sql, $match) === 1 ? $match[1] : '')
        ->filter()
        ->unique()
        ->values()
        ->all();

    expect($tables)->toBe(['payments', 'payment_intents'])
        ->and(savedCardOrders($this->buyer)->sole()->status)->toBe($status);
})->with(['refused' => [-1, 'failed'], 'held' => [1, 'pending']]);

it('never asks the provider about a cancelled order, even one still marked as held', function (): void {
    savedCardGateway(savedCardAnswer(1));
    payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'pending');
    savedCardOrders($this->buyer)->sole()->forceFill(['status' => 'cancelled'])->save();

    $this->travel(40)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'payment/status'));
});

it('still answers the provider when the failure notice cannot be written', function (): void {
    Exceptions::fake();
    $prepareId = null;
    savedCardGateway(function ($request) use (&$prepareId) {
        $prepareId = clickPrepares(chargedIntent($request));

        return Http::response(['error_code' => 0, 'payment_id' => 5346, 'payment_status' => 1]);
    });
    payWithSavedCard($this->buyer)->assertOk();
    $order = savedCardOrders($this->buyer)->sole();
    Notification::creating(fn () => throw new RuntimeException('notice store unavailable'));

    clickCompletesWith($order, $prepareId, -5017)->assertJsonPath('error', -9);

    Exceptions::assertReported(RuntimeException::class);
    expect($order->fresh()->status)->toBe('cancelled');
});

function completeAuditStatus(): string
{
    return (string) WebhookEvent::query()->where('external_event_id', 'like', 'click:1:%')->sole()->status;
}

it('accepts a completion of the very payment that already settled the order', function (int $directStatus): void {
    $prepareId = null;
    savedCardGateway(function ($request) use (&$prepareId, $directStatus) {
        $prepareId = clickPrepares(chargedIntent($request));

        return Http::response(['error_code' => 0, 'payment_id' => 5346, 'payment_status' => $directStatus]);
    }, fn () => Http::response(['error_code' => 0, 'payment_id' => 5346, 'payment_status' => 2]));
    payWithSavedCard($this->buyer)->assertOk();
    $this->travel(3)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);
    $order = savedCardOrders($this->buyer)->sole();
    $period = Subscription::query()->where('user_id', $this->buyer->getKey())->where('source', 'payment')->sole()->current_period_ends_at;
    expect($order->status)->toBe('paid');

    clickCompletesWith($order, $prepareId, 0, ['click_paydoc_id' => 5346])
        ->assertJsonPath('error', 0)
        ->assertJsonPath('merchant_confirm_id', $order->payment->getKey());

    expect(PaymentTransaction::query()->sole()->status)->toBe('paid')
        ->and(completeAuditStatus())->toBe('processed')
        ->and(Payment::query()->where('user_id', $this->buyer->getKey())->count())->toBe(1)
        ->and(Subscription::query()->where('user_id', $this->buyer->getKey())->where('source', 'payment')->sole()->current_period_ends_at->equalTo($period))->toBeTrue();
})->with(['settled by the direct answer' => 2, 'settled by reconciliation' => 1]);

it('still refuses a completion of any other payment for a paid order', function (int|string $paydocId, ?string $storedId): void {
    $prepareId = null;
    savedCardGateway(function ($request) use (&$prepareId) {
        $prepareId = clickPrepares(chargedIntent($request));

        return Http::response(['error_code' => 0, 'payment_id' => 5346, 'payment_status' => 2]);
    });
    payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'paid');
    $order = savedCardOrders($this->buyer)->sole();
    $order->payment->forceFill(['external_transaction_id' => $storedId])->save();

    clickCompletesWith($order, $prepareId, 0, ['click_paydoc_id' => $paydocId])->assertJsonPath('error', -4);

    expect(PaymentTransaction::query()->sole()->status)->toBe('prepared')
        ->and(completeAuditStatus())->toBe('ignored');
})->with([
    'another id' => [5347, '5346'],
    'no id on either side' => ['', null],
]);

it('refuses a second completion on the hosted rail even with a matching payment id', function (): void {
    $order = app(CheckoutService::class)->createIntent($this->buyer, 'premium', 'click', null)['intent']->fresh();
    $reference = ['merchant_trans_id' => data_get($order->metadata, 'merchant_reference')];
    $prepareId = clickPrepares($order, $reference);
    app(CheckoutService::class)->confirmPaid($order, '5346', []);

    clickCompletesWith($order, $prepareId, 0, $reference + ['click_paydoc_id' => 5346])->assertJsonPath('error', -4);

    expect(PaymentTransaction::query()->sole()->status)->toBe('prepared');
});

it('settles an order from the callbacks that arrive during the charge', function (): void {
    savedCardGateway(function ($request) {
        $intent = chargedIntent($request);
        clickCompletesWith($intent, clickPrepares($intent), 0)->assertJsonPath('error', 0);

        return Http::response(['error_code' => 0, 'payment_id' => 5346, 'payment_status' => 2]);
    });

    payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'paid');
    $order = savedCardOrders($this->buyer)->sole();

    expect($order->payment->external_transaction_id)->toBe('40077')
        ->and(PaymentTransaction::query()->sole()->status)->toBe('paid')
        ->and(completeAuditStatus())->toBe('processed')
        ->and(failureNotices($this->buyer))->toBe(0)
        ->and(chargedAuditRows($this->buyer))->toBe(1)
        ->and(Subscription::query()->where('user_id', $this->buyer->getKey())->where('source', 'payment')->sole()->auto_renew)->toBeTrue();
});

it('recognises the payment id a held order was given after a callback settled it', function (): void {
    $prepareIds = [];
    savedCardGateway(function ($request) use (&$prepareIds) {
        foreach ([40077, 40078] as $transactionId) {
            $prepareIds[$transactionId] = clickPrepares(chargedIntent($request), ['click_trans_id' => $transactionId]);
        }

        return Http::response(['error_code' => 0, 'payment_id' => 5346, 'payment_status' => 1]);
    });
    payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'pending');
    $order = savedCardOrders($this->buyer)->sole();

    clickCompletesWith($order, $prepareIds[40077], 0)->assertJsonPath('error', 0);
    clickCompletesWith($order, $prepareIds[40078], 0, ['click_trans_id' => 40078])->assertJsonPath('error', 0);

    expect($order->payment->fresh()->external_transaction_id)->toBe('40077')
        ->and(PaymentTransaction::query()->pluck('status', 'external_id')->all())->toBe([40077 => 'paid', 40078 => 'paid']);
});

function payAndLoseTheOutcome(User $user, array $extra = []): PaymentIntent
{
    $armed = true;
    PaymentIntent::saving(function (PaymentIntent $intent) use (&$armed): void {
        if ($armed && data_get($intent->metadata, 'charge_pending')) {
            throw new RuntimeException('the outcome was not recorded');
        }
    });

    payWithSavedCard($user, extra: $extra)->assertOk()->assertJsonPath('status', 'pending');
    $armed = false;

    return savedCardOrders($user)->sole();
}

function unansweredPurchases(): int
{
    return app(BillingInvariantMonitor::class)->snapshot()['card_purchases_unanswered'];
}

function statusLookups(): int
{
    return Http::recorded(fn ($request) => str_contains($request->url(), 'payment/status'))->count();
}

function paymentsAdmin(): User
{
    test()->seed(RolesAndPermissionsSeeder::class);
    $admin = User::factory()->admin()->create();
    $admin->assignRole(config('admin.roles.superadmin'));
    test()->actingAs($admin);
    test()->actingAs($admin, 'admin');
    Filament::setCurrentPanel('admin');

    return $admin;
}

it('notes the time on a purchase before the charge is sent, and only when a charge is sent', function (): void {
    $noted = [];
    savedCardGateway(function ($request) use (&$noted) {
        $noted[] = data_get(chargedIntent($request)->metadata, 'charge_attempted_at');

        return Http::response(['error_code' => 0, 'payment_id' => 5346, 'payment_status' => 2]);
    });
    $this->freezeSecond();
    payWithSavedCard($this->buyer)->assertOk();
    $free = User::factory()->create(['email_verified_at' => now()]);
    PromoCode::query()->create(['code' => 'FREEONE', 'type' => 'percent', 'value_minor' => 10000, 'currency' => 'UZS', 'max_uses' => 5, 'per_user_limit' => 1, 'is_active' => true]);

    payWithSavedCard($free, extra: ['promo_code' => 'FREEONE'])->assertOk()->assertJsonPath('status', 'paid');

    expect($noted)->toBe([now()->toIso8601String()])
        ->and(data_get(savedCardOrders($free)->sole()->metadata, 'charge_attempted_at'))->toBeNull();
});

it('settles a purchase whose outcome was never recorded and does not charge it again meanwhile', function (): void {
    savedCardGateway(savedCardAnswer(1), clickAnswer(5346, 2));
    $order = payAndLoseTheOutcome($this->buyer);

    payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'pending')
        ->assertJsonPath('redirect_url', fn (string $url): bool => str_contains($url, $order->public_id));
    expect(savedCardPaymentRequests())->toBe(1);

    $this->travel(3)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);
    $subscription = Subscription::query()->where('user_id', $this->buyer->getKey())->where('source', 'payment')->sole();

    expect($order->fresh()->status)->toBe('paid')
        ->and($order->payment->fresh()->external_transaction_id)->toBe('5346')
        ->and($subscription->auto_renew)->toBeTrue()
        ->and(savedCardPaymentRequests())->toBe(1);
});

it('answers a charge whose outcome could not be stored as pending and reports the failure', function (int $paymentStatus): void {
    Exceptions::fake();
    savedCardGateway(savedCardAnswer($paymentStatus));
    Subscription::creating(fn () => throw new RuntimeException('activation store unavailable'));

    $order = payAndLoseTheOutcome($this->buyer);

    Exceptions::assertReported(RuntimeException::class);
    expect($order->status)->toBe('pending')
        ->and(data_get($order->metadata, 'charge_pending'))->toBeNull();
})->with(['still processing' => 1, 'taken' => 2]);

it('does not charge an unanswered purchase again before its three days are over', function (): void {
    savedCardGateway(savedCardAnswer(1));
    $order = payAndLoseTheOutcome($this->buyer);

    foreach ([2, 69] as $hours) {
        $this->travel($hours)->hours();
        $this->artisan('billing:expire-pending')->assertExitCode(0);
        payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'pending')
            ->assertJsonPath('redirect_url', fn (string $url): bool => str_contains($url, $order->public_id));
    }
    $order->fresh()->forceFill(['status' => 'expired'])->save();
    payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'pending');
    expect(savedCardPaymentRequests())->toBe(1);

    $this->travel(2)->hours();
    payWithSavedCard($this->buyer)->assertOk();
    expect(savedCardPaymentRequests())->toBe(2);
});

it('shows an unanswered purchase as being processed, not as expired', function (): void {
    savedCardGateway(savedCardAnswer(1));
    $order = payAndLoseTheOutcome($this->buyer);
    $hosted = app(CheckoutService::class)->createIntent($this->buyer, 'premium', 'click', null)['intent']->fresh();
    $order->forceFill(['status' => 'expired'])->save();

    expect(app(CheckoutService::class)->returnState($order->fresh()))->toBe('pending')
        ->and(app(CheckoutService::class)->isResumable($hosted))->toBeFalse();
});

it('fails an unanswered purchase the provider never saw and stops counting it', function (): void {
    config(['edugames.payments.click.not_found_error_codes' => [-44]]);
    $promo = savedCardPromo();
    savedCardGateway(savedCardAnswer(1));
    $order = payAndLoseTheOutcome($this->buyer, ['promo_code' => 'TENOFF']);

    $this->travel(31)->minutes();
    expect(unansweredPurchases())->toBe(1);
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($order->fresh()->status)->toBe('failed')
        ->and($promo->fresh()->uses_count)->toBe(0)
        ->and(failureNotices($this->buyer))->toBe(1)
        ->and(unansweredPurchases())->toBe(0);
});

it('counts an unanswered purchase after half an hour, open or expired', function (string $status): void {
    savedCardGateway(savedCardAnswer(1));
    $order = payAndLoseTheOutcome($this->buyer);
    $order->forceFill(['status' => $status])->save();

    $this->travel(29)->minutes();
    expect(unansweredPurchases())->toBe(0);
    $this->travel(2)->minutes();
    expect(unansweredPurchases())->toBe(1);
})->with(['pending', 'expired']);

it('stops asking about an unanswered purchase after the last allowed attempt', function (int $attempts, int $lookups): void {
    savedCardGateway(savedCardAnswer(1));
    $order = payAndLoseTheOutcome($this->buyer);
    $order->forceFill(['metadata' => [...$order->metadata, 'reconcile_attempts' => $attempts]])->save();
    $this->travel(3)->minutes();

    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect(statusLookups())->toBe($lookups)
        ->and(data_get($order->fresh()->metadata, 'reconcile_attempts'))->toBe($attempts + $lookups);
})->with(['one left' => [287, 1], 'none left' => [288, 0]]);

it('leaves every other card order out of the unanswered purchases', function (array $attributes, array $metadata, string $provider = 'click_card'): void {
    savedCardGateway(savedCardAnswer(1));
    $order = payAndLoseTheOutcome($this->buyer);
    $order->forceFill([
        'provider_id' => PaymentProvider::query()->where('code', $provider)->value('id'),
        'metadata' => array_filter([...$order->metadata, ...$metadata], fn (mixed $value): bool => $value !== null),
        ...$attributes,
    ])->save();
    $this->travel(31)->minutes();
    paymentsAdmin();

    expect(unansweredPurchases())->toBe(0);
    Livewire::test(ListPayments::class)->assertActionHidden(TestAction::make('resolve_held_renewal')->table($order->payment));

    if (! ($metadata['charge_pending'] ?? false)) {
        $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);
        expect(statusLookups())->toBe(0);
    }
})->with([
    'created before the time was noted' => [[], ['charge_attempted_at' => null]],
    'refused' => [['status' => 'failed'], []],
    'cancelled' => [['status' => 'cancelled'], []],
    'settled' => [['status' => 'paid'], []],
    'held with a recorded outcome' => [[], ['charge_pending' => true]],
    'another rail' => [[], [], 'click'],
]);

it('keeps a refused purchase out of the unanswered ones', function (): void {
    savedCardGateway(['error_code' => -5017, 'error_note' => 'Declined']);
    payWithSavedCard($this->buyer)->assertStatus(422);
    $this->travel(31)->minutes();

    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect(data_get(savedCardOrders($this->buyer)->sole()->metadata, 'charge_attempted_at'))->not->toBeNull()
        ->and(unansweredPurchases())->toBe(0)
        ->and(statusLookups())->toBe(0);
});

it('leaves a renewal to the renewal count', function (): void {
    savedCardGateway(savedCardAnswer(1));
    $order = payAndLoseTheOutcome($this->buyer);
    $order->forceFill(['metadata' => [...$order->metadata, 'renewal_origin' => true]])->save();
    $this->travel(31)->minutes();

    expect(unansweredPurchases())->toBe(0)
        ->and(app(BillingInvariantMonitor::class)->snapshot()['renewal_intents_unsent_unresolved'])->toBe(1);
});

it('lets an operator settle or fail an unanswered purchase from the payments list', function (string $outcome, int $clickStatus): void {
    savedCardGateway(savedCardAnswer(1), fn () => null);
    $order = payAndLoseTheOutcome($this->buyer);
    $status = clickAnswer(5346, $clickStatus);
    Http::swap(new Illuminate\Http\Client\Factory);
    Http::fake(['*payment/status*' => $status]);
    paymentsAdmin();
    $action = TestAction::make('resolve_held_renewal')->table($order->payment);

    $this->travel(29)->minutes();
    Livewire::test(ListPayments::class)->assertActionHidden($action);
    $this->travel(2)->minutes();
    expect(unansweredPurchases())->toBe(1);

    Livewire::test(ListPayments::class)
        ->assertActionVisible($action)
        ->callAction($action, ['outcome' => $outcome, 'click_payment_id' => '5346', 'reason' => 'Checked the cabinet.'])
        ->assertHasNoActionErrors();

    expect($order->fresh()->status)->toBe($outcome)
        ->and(unansweredPurchases())->toBe(0)
        ->and(AdminAuditLog::query()->where('action', 'payment.purchase_resolved')->sole()->summary)->toBe(__('admin.audit.summaries.payment_renewal_resolved'))
        ->and(AdminAuditLog::query()->where('action', 'payment.renewal_resolved')->count())->toBe(0);
})->with([
    'paid' => ['paid', 2],
    'failed' => ['failed', -1],
]);

it('offers a held purchase to the operator once the provider had two days to answer', function (): void {
    savedCardGateway(savedCardAnswer(1), clickAnswer(errorCode: 0));
    payWithSavedCard($this->buyer)->assertOk()->assertJsonPath('status', 'pending');
    $order = savedCardOrders($this->buyer)->sole();
    paymentsAdmin();
    $action = TestAction::make('resolve_held_renewal')->table($order->payment);

    $this->travel(47)->hours();
    Livewire::test(ListPayments::class)->assertActionHidden($action);
    $this->travel(2)->hours();

    Livewire::test(ListPayments::class)
        ->assertActionVisible($action)
        ->callAction($action, ['outcome' => 'failed', 'reason' => 'Checked the cabinet.'])
        ->assertHasNoActionErrors();

    expect($order->fresh()->status)->toBe('failed')
        ->and(data_get($order->fresh()->metadata, 'charge_pending'))->toBeFalse();
});

it('describes the operator action without calling the payment a renewal', function (string $locale, string $word): void {
    $texts = collect(trans('admin.payments', locale: $locale))
        ->filter(fn (mixed $text, string $key): bool => str_starts_with($key, 'resolve_held_renewal'))
        ->push(trans('admin.actions.resolve_held_renewal', locale: $locale))
        ->push(trans('admin.audit.summaries.payment_renewal_resolved', locale: $locale));

    expect($texts->count())->toBe(25)
        ->and($texts->filter(fn (string $text): bool => str_contains(mb_strtolower($text), $word))->all())->toBe([]);
})->with([['en', 'renewal'], ['uz', 'uzaytir']]);

it('decides from the loaded row that an ordinary open order is not held', function (): void {
    $order = app(CheckoutService::class)->createIntent($this->buyer, 'premium', 'click', null)['intent']->fresh();
    $payment = $order->payment()->with('intent')->sole();
    DB::enableQueryLog();

    expect(app(CheckoutService::class)->heldCardOrder($payment))->toBeNull()
        ->and(DB::getQueryLog())->toBe([]);
});

function campaignPriced(User $user, string $plan): void
{
    $campaign = PlanPriceCampaign::query()->firstOrCreate(['plan_id' => Plan::query()->where('code', $plan)->value('id')], [
        'name' => 'Launch',
        'amount_minor' => 1_900_000,
        'starts_at' => now()->subHour(),
        'ends_at' => now()->addDay(),
        'hold_minutes' => 10,
        'is_active' => true,
    ]);
    PlanPriceCampaignHold::query()->create([
        'user_id' => $user->getKey(),
        'campaign_id' => $campaign->getKey(),
        'started_at' => now(),
        'expires_at' => now()->addMinutes(10),
        'lapsed_on' => app(PlanPriceCampaignService::class)->localDay(),
    ]);
}

it('leaves one payable campaign-priced order when the saved card is charged', function (): void {
    $statuses = [];
    $hosted = null;
    savedCardGateway(function () use (&$statuses, &$hosted) {
        $statuses = [$hosted->fresh()->status, $hosted->payment->fresh()->status->value];

        return Http::response(['error_code' => 0, 'payment_id' => 5346, 'payment_status' => 2]);
    });
    $other = User::factory()->create(['email_verified_at' => now()]);
    campaignPriced($this->buyer, 'plus');
    campaignPriced($other, 'plus');
    $order = fn (User $user, string $plan): PaymentIntent => app(CheckoutService::class)->createIntent($user, $plan, 'click', null)['intent']->fresh(['payment']);
    $listPriced = $order($this->buyer, 'premium');
    $hosted = $order($this->buyer, 'plus');
    $foreign = $order($other, 'plus');

    payWithSavedCard($this->buyer, 'plus')->assertOk()->assertJsonPath('status', 'paid');

    expect((int) data_get($hosted->metadata, 'campaign_discount_minor'))->toBeGreaterThan(0)
        ->and($statuses)->toBe(['expired', 'expired'])
        ->and(savedCardOrders($this->buyer)->last()->status)->toBe('paid')
        ->and($listPriced->fresh()->status)->toBe('pending')
        ->and($foreign->fresh()->status)->toBe('pending');
});

it('keeps a held campaign-priced order when the saved card pays for another plan', function (): void {
    savedCardGateway(savedCardAnswer(1));
    campaignPriced($this->buyer, 'plus');
    campaignPriced($this->buyer, 'premium');
    payWithSavedCard($this->buyer, 'plus')->assertOk()->assertJsonPath('status', 'pending');

    payWithSavedCard($this->buyer, 'premium')->assertOk()->assertJsonPath('status', 'pending');

    expect(savedCardOrders($this->buyer)->pluck('status')->all())->toBe(['pending', 'pending'])
        ->and(savedCardPaymentRequests())->toBe(2);
});

it('keeps a campaign-priced order when the saved card pays a list price', function (): void {
    savedCardGateway(savedCardAnswer(2));
    campaignPriced($this->buyer, 'plus');
    $hosted = app(CheckoutService::class)->createIntent($this->buyer, 'plus', 'click', null)['intent'];

    payWithSavedCard($this->buyer, 'premium')->assertOk()->assertJsonPath('status', 'paid');

    expect($hosted->fresh()->status)->toBe('pending');
});
