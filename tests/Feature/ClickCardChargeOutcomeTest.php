<?php

use App\Models\PaymentIntent;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(fn () => publishLegalArchive());

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    Queue::fake();
    $this->travelTo(Carbon::parse('2026-06-15 12:00:00'));

    config([
        'edugames.payments.click.recurring_enabled' => true,
        'edugames.payments.click.recurring_user_ids' => '',
        'edugames.payments.click.service_id' => '12345',
        'edugames.payments.click.merchant_id' => 'm-1',
        'edugames.payments.click.merchant_user_id' => 'muid',
        'edugames.payments.click.secret_key' => 'secret-key',
        'edugames.payments.click.card_api_url' => 'https://api.click.uz/v2/merchant/',
        'edugames.payments.click.recurring_max_failures' => 3,
        'edugames.payments.click.recurring_renew_before_days' => 1,
    ]);
});

/**
 * @param  array<string, mixed>|Closure  $payment
 * @param  array<string, mixed>|Closure|null  $status
 */
function fakeClickChargeOutcome(array|Closure $payment, array|Closure|null $status = null): void
{
    Http::fake([
        '*card_token/payment' => $payment instanceof Closure ? $payment : Http::response($payment),
        '*payment/status*' => $status instanceof Closure ? $status : ($status === null ? clickAnswer(errorCode: -44, errorNote: 'Платеж не найден') : Http::response($status)),
        '*' => Http::response(['error_code' => 0], 200),
    ]);
}

function outcomeCard(User $user): PaymentMethod
{
    return PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-OUTCOME',
        'card_number_masked' => '**** **** **** 1234',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => now(),
    ]);
}

function buyWithCard(User $user, PaymentMethod $method): Illuminate\Testing\TestResponse
{
    return test()->actingAs($user)->postJson(route('checkout.card.verify', ['locale' => 'uz']), [
        'method_id' => $method->getKey(),
        'sms_code' => '12345',
        'plan_code' => 'premium',
    ]);
}

function paidSubscriptionCount(User $user): int
{
    return Subscription::query()->where('user_id', $user->getKey())->where('source', 'payment')->count();
}

it('holds a charge Click reports as still processing and grants nothing', function (): void {
    fakeClickChargeOutcome(['error_code' => 0, 'error_note' => 'Success', 'payment_id' => 5346, 'payment_status' => 1]);
    $user = User::factory()->create(['email_verified_at' => now()]);

    buyWithCard($user, outcomeCard($user))->assertOk()->assertJsonPath('status', 'pending');

    $intent = PaymentIntent::query()->where('user_id', $user->getKey())->latest('id')->firstOrFail();

    expect($intent->status)->toBe('pending')
        ->and($intent->metadata['charge_pending'])->toBeTrue()
        ->and($intent->metadata['click_payment_id'])->toBe('5346')
        ->and($intent->payment->status->value)->toBe('pending')
        ->and($intent->payment->external_transaction_id)->toBe('5346')
        ->and(paidSubscriptionCount($user))->toBe(0);
});

it('holds a charge whose answer never arrived instead of failing it', function (): void {
    fakeClickChargeOutcome(fn () => throw new ConnectionException('timed out'));
    $user = User::factory()->create(['email_verified_at' => now()]);

    buyWithCard($user, outcomeCard($user))->assertOk()->assertJsonPath('status', 'pending');

    $intent = PaymentIntent::query()->where('user_id', $user->getKey())->latest('id')->firstOrFail();

    expect($intent->status)->toBe('pending')
        ->and($intent->metadata['charge_pending'])->toBeTrue()
        ->and($intent->metadata['click_payment_id'])->toBeNull()
        ->and(paidSubscriptionCount($user))->toBe(0);
});

it('refuses a charge Click answers with success code but a negative payment status', function (): void {
    fakeClickChargeOutcome(['error_code' => 0, 'error_note' => 'Абонент не найден', 'payment_id' => 5346, 'payment_status' => -2046]);
    $user = User::factory()->create(['email_verified_at' => now()]);

    buyWithCard($user, outcomeCard($user))->assertStatus(422);

    $intent = PaymentIntent::query()->where('user_id', $user->getKey())->latest('id')->firstOrFail();

    expect($intent->status)->toBe('failed')
        ->and(paidSubscriptionCount($user))->toBe(0);
});

it('grants the held purchase with auto-renew once Click confirms it', function (): void {
    fakeClickChargeOutcome(
        ['error_code' => 0, 'payment_id' => 5346, 'payment_status' => 1],
        clickAnswer(5346, 2),
    );
    $user = User::factory()->create(['email_verified_at' => now()]);
    $method = outcomeCard($user);
    buyWithCard($user, $method)->assertOk();

    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);
    expect(paidSubscriptionCount($user))->toBe(0);

    $this->travel(3)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    $intent = PaymentIntent::query()->where('user_id', $user->getKey())->latest('id')->firstOrFail();
    $subscription = Subscription::query()->where('user_id', $user->getKey())->where('source', 'payment')->firstOrFail();

    expect($intent->status)->toBe('paid')
        ->and($intent->metadata['charge_pending'])->toBeFalse()
        ->and($subscription->auto_renew)->toBeTrue()
        ->and($subscription->payment_method_id)->toBe($method->getKey())
        ->and((int) $subscription->renewal_amount_minor)->toBeGreaterThan(0);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'payment/status/12345/5346'));
});

it('fails the held purchase when Click reports it refused', function (): void {
    fakeClickChargeOutcome(
        ['error_code' => 0, 'payment_id' => 5346, 'payment_status' => 1],
        clickAnswer(5346, -2046),
    );
    $user = User::factory()->create(['email_verified_at' => now()]);
    buyWithCard($user, outcomeCard($user))->assertOk();

    $this->travel(3)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    $intent = PaymentIntent::query()->where('user_id', $user->getKey())->latest('id')->firstOrFail();

    expect($intent->status)->toBe('failed')
        ->and($intent->metadata['charge_pending'])->toBeFalse()
        ->and($intent->payment->status->value)->toBe('failed')
        ->and(paidSubscriptionCount($user))->toBe(0);
});

it('looks an unanswered charge up by its reference and fails it only after Click has had time to see it', function (): void {
    config(['edugames.payments.click.not_found_error_codes' => [-44]]);
    fakeClickChargeOutcome(fn () => throw new ConnectionException('timed out'));
    $user = User::factory()->create(['email_verified_at' => now()]);
    buyWithCard($user, outcomeCard($user))->assertOk();
    $intent = PaymentIntent::query()->where('user_id', $user->getKey())->latest('id')->firstOrFail();

    $this->travel(10)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);
    expect($intent->fresh()->status)->toBe('pending');

    Http::assertSent(fn ($request) => str_contains($request->url(), 'payment/status_by_mti/12345/'.$intent->public_id.'/2026-06-15'));

    $this->travel(25)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);
    expect($intent->fresh()->status)->toBe('failed');
});

it('never reads a Click status error as "not found" until the code is confirmed in config', function (array $status): void {
    config(['edugames.payments.click.not_found_error_codes' => []]);
    fakeClickChargeOutcome(fn () => throw new ConnectionException('timed out'), clickAnswer(errorCode: $status['error_code'], errorNote: $status['error_note']));
    Log::spy();
    $user = User::factory()->create(['email_verified_at' => now()]);
    buyWithCard($user, outcomeCard($user))->assertOk();
    $intent = PaymentIntent::query()->where('user_id', $user->getKey())->latest('id')->firstOrFail();

    $this->travel(40)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($intent->fresh()->status)->toBe('pending');

    $this->travel(5)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($intent->fresh()->status)->toBe('pending');
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context): bool => $message === 'billing.card_token.status_unknown'
            && $context['error_code'] === $status['error_code']
            && $context['payment_intent_id'] === $intent->getKey())
        ->once();
})->with([
    'payment not found' => [['error_code' => -44, 'error_note' => 'Платеж не найден']],
    'undocumented code' => [['error_code' => -16, 'error_note' => 'Unknown']],
    'insufficient funds wording' => [['error_code' => -5017, 'error_note' => 'Недостаточно средств']],
]);

it('maps only a configured code to "not found" and keeps every other code pending', function (): void {
    config(['edugames.payments.click.not_found_error_codes' => [-44]]);

    fakeClickChargeOutcome(fn () => throw new ConnectionException('timed out'), clickAnswer(errorCode: -16, errorNote: 'Unknown'));
    $pendingUser = User::factory()->create(['email_verified_at' => now()]);
    buyWithCard($pendingUser, outcomeCard($pendingUser))->assertOk();

    $this->travel(40)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect(PaymentIntent::query()->where('user_id', $pendingUser->getKey())->latest('id')->value('status'))->toBe('pending');
});

it('looks a charge that crossed midnight up under the next day even when Click does not confirm absence', function (): void {
    config(['edugames.payments.click.not_found_error_codes' => []]);
    $this->travelTo(Carbon::parse('2026-06-15 23:50:00'));
    Http::fake([
        '*card_token/payment' => fn () => throw new ConnectionException('timed out'),
        '*payment/status_by_mti/*/2026-06-15' => clickAnswer(errorCode: -44, errorNote: 'Платеж не найден'),
        '*payment/status_by_mti/*/2026-06-16' => clickAnswer(9001),
        '*payment/status/*' => clickAnswer(9001, 2),
        '*' => Http::response(['error_code' => 0], 200),
    ]);
    $user = User::factory()->create(['email_verified_at' => now()]);
    buyWithCard($user, outcomeCard($user))->assertOk();
    $intent = PaymentIntent::query()->where('user_id', $user->getKey())->latest('id')->firstOrFail();

    $this->travelTo(Carbon::parse('2026-06-16 00:30:00'));
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($intent->fresh()->status)->toBe('paid')
        ->and(paidSubscriptionCount($user))->toBe(1);
});

it('raises the stale-charge alert once for a charge that stays unresolved for two days', function (): void {
    config(['edugames.payments.click.not_found_error_codes' => []]);
    fakeClickChargeOutcome(fn () => throw new ConnectionException('timed out'), clickAnswer(errorCode: -44, errorNote: 'Платеж не найден'));
    $user = User::factory()->create(['email_verified_at' => now()]);
    buyWithCard($user, outcomeCard($user))->assertOk();
    $intent = PaymentIntent::query()->where('user_id', $user->getKey())->latest('id')->firstOrFail();

    $this->travel(49)->hours();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);
    $this->travel(5)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect(App\Models\PaymentEvent::query()->where('event', App\Models\PaymentEvent::CARD_CHARGE_PENDING_STALE)->count())->toBe(1)
        ->and(data_get($intent->fresh()->metadata, 'charge_alerted'))->toBeTrue()
        ->and($intent->fresh()->status)->toBe('pending');
});

it('keeps the renewal claim while a renewal charge stays unresolved under the default config', function (): void {
    config(['edugames.payments.click.not_found_error_codes' => []]);
    fakeClickChargeOutcome(fn () => throw new ConnectionException('timed out'), clickAnswer(errorCode: -44, errorNote: 'Платеж не найден'));
    $user = User::factory()->create(['email_verified_at' => now()]);
    $method = outcomeCard($user);
    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->addHours(12),
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addHours(12),
        'auto_renew' => true,
        'payment_method_id' => $method->getKey(),
        'renewal_amount_minor' => Plan::query()->where('code', 'plus')->value('price_minor'),
    ]);

    $this->artisan('billing:charge-renewals')->assertExitCode(0);
    $claimed = $subscription->fresh()->renewal_claimed_period;
    $claimedAt = $subscription->fresh()->renewal_claimed_at;

    $this->travel(40)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);
    $this->travel(7)->hours();
    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    expect($claimed)->not->toBeNull()
        ->and($subscription->fresh()->renewal_claimed_period)->toBe($claimed)
        ->and($subscription->fresh()->renewal_claimed_at?->toIso8601String())->toBe($claimedAt?->toIso8601String())
        ->and(PaymentIntent::query()->where('user_id', $user->getKey())->count())->toBe(1)
        ->and(PaymentIntent::query()->where('user_id', $user->getKey())->value('status'))->toBe('pending');
});

it('neither counts nor retries a renewal whose outcome is unknown, and counts it once Click refuses it', function (): void {
    fakeClickChargeOutcome(
        ['error_code' => 0, 'payment_id' => 7001, 'payment_status' => 1],
        clickAnswer(7001, -5017),
    );
    $user = User::factory()->create(['email_verified_at' => now()]);
    $method = outcomeCard($user);
    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->addHours(12),
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addHours(12),
        'auto_renew' => true,
        'payment_method_id' => $method->getKey(),
        'renewal_amount_minor' => Plan::query()->where('code', 'plus')->value('price_minor'),
    ]);

    $this->artisan('billing:charge-renewals')->assertExitCode(0);
    $subscription->refresh();

    expect($subscription->auto_renew_failures)->toBe(0)
        ->and($subscription->renewal_claimed_period)->not->toBeNull();

    $this->travel(7)->hours();
    $this->artisan('billing:charge-renewals')->assertExitCode(0);
    expect(Http::recorded(fn ($request) => str_contains($request->url(), 'card_token/payment')))->toHaveCount(1);

    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);
    $subscription->refresh();

    expect($subscription->auto_renew_failures)->toBe(1)
        ->and($subscription->renewal_claimed_period)->toBeNull()
        ->and($subscription->auto_renew)->toBeTrue();
});

it('offers the saved-card checkout only to the allowlisted users while the list is set', function (): void {
    fakeClickChargeOutcome(['error_code' => 0, 'payment_id' => 1, 'payment_status' => 2]);
    $allowed = User::factory()->create(['email_verified_at' => now()]);
    $other = User::factory()->create(['email_verified_at' => now()]);
    config(['edugames.payments.click.recurring_user_ids' => (string) $allowed->getKey()]);

    $request = fn (User $user) => $this->actingAs($user)->postJson(route('checkout.card.request', ['locale' => 'uz']), [
        'card_number' => '8600 1234 1234 1234',
        'expire_date' => '12/29',
    ]);

    $request($other)->assertNotFound();
    buyWithCard($other, outcomeCard($other))->assertNotFound();
    $request($allowed)->assertStatus(422);
});

it('names a saved-card subscription that renews itself apart from one the user pays by hand', function (): void {
    $user = User::factory()->create();
    $method = outcomeCard($user);
    $plan = Plan::query()->where('code', 'plus')->value('id');
    $row = fn (array $attributes) => Subscription::query()->create($attributes + [
        'user_id' => $user->getKey(),
        'plan_id' => $plan,
        'status' => 'expired',
        'source' => 'payment',
    ]);

    $card = $row(['auto_renew' => true, 'payment_method_id' => $method->getKey()]);
    $off = $row(['auto_renew' => false, 'payment_method_id' => $method->getKey()]);
    $none = $row(['auto_renew' => false]);
    $provider = $row(['auto_renew' => true, 'provider_subscription_id' => 'ls-1']);

    expect($card->renewalState())->toBe(Subscription::RENEWAL_CARD_AUTO)
        ->and($off->renewalState())->toBe(Subscription::RENEWAL_MANUAL)
        ->and($none->renewalState())->toBe(Subscription::RENEWAL_MANUAL)
        ->and($provider->renewalState())->toBe(Subscription::RENEWAL_PROVIDER_RENEWING)
        ->and(Subscription::query()->cardAutoRenewing()->pluck('id')->all())->toBe([$card->getKey()])
        ->and(Subscription::query()->locallyRenewed()->whereNot(fn ($q) => $q->cardAutoRenewing())->pluck('id')->sort()->values()->all())
        ->toBe([$off->getKey(), $none->getKey()]);

    expect(DB::table('subscriptions')->count())->toBe(4);
});

it('keeps a purchase the Click callback already confirmed when the direct answer reads as refused', function (): void {
    fakeClickChargeOutcome(function ($request) {
        $intent = PaymentIntent::query()->where('public_id', $request['transaction_parameter'])->firstOrFail();
        app(App\Services\Billing\CheckoutService::class)->confirmPaid($intent, '30077', []);

        return Http::response(['error_code' => -5017, 'error_note' => 'Declined']);
    });
    $user = User::factory()->create(['email_verified_at' => now()]);
    $method = outcomeCard($user);

    buyWithCard($user, $method)->assertOk()->assertJsonPath('status', 'paid');

    $intent = PaymentIntent::query()->where('user_id', $user->getKey())->latest('id')->firstOrFail();
    $subscription = Subscription::query()->where('user_id', $user->getKey())->where('source', 'payment')->firstOrFail();

    expect($intent->status)->toBe('paid')
        ->and($intent->payment->status->value)->toBe('paid')
        ->and($subscription->auto_renew)->toBeTrue()
        ->and($subscription->payment_method_id)->toBe($method->getKey());
});

it('links the saved card when Click completes a charge this side had already given up on', function (): void {
    config(['edugames.payments.click.allowed_ips' => [], 'edugames.payments.click.not_found_error_codes' => [-44]]);
    fakeClickChargeOutcome(fn () => throw new ConnectionException('timed out'));
    $user = User::factory()->create(['email_verified_at' => now()]);
    $method = outcomeCard($user);
    buyWithCard($user, $method)->assertOk();
    $intent = PaymentIntent::query()->where('user_id', $user->getKey())->latest('id')->firstOrFail();

    $transaction = App\Models\PaymentTransaction::query()->create([
        'payment_id' => $intent->payment->getKey(),
        'provider_id' => $intent->provider_id,
        'external_id' => '30088',
        'type' => 'charge',
        'status' => 'prepared',
        'amount_minor' => $intent->amount_minor,
        'payload' => ['merchant_trans_id' => $intent->public_id],
    ]);

    $this->travel(35)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);
    expect($intent->fresh()->status)->toBe('failed');

    $payload = [
        'click_trans_id' => 30088,
        'service_id' => '12345',
        'click_paydoc_id' => 20088,
        'merchant_trans_id' => $intent->public_id,
        'merchant_prepare_id' => $transaction->getKey(),
        'amount' => App\Support\Money::major((int) $intent->amount_minor),
        'action' => 1,
        'error' => 0,
        'sign_time' => (string) now()->timestamp,
    ];
    $payload['sign_string'] = signClickWebhook($payload, 'secret-key', true);

    $this->postJson('/payments/click/webhook', $payload)->assertOk()->assertJsonPath('error', 0);

    $subscription = Subscription::query()->where('user_id', $user->getKey())->where('source', 'payment')->firstOrFail();

    expect($intent->fresh()->status)->toBe('paid')
        ->and($subscription->auto_renew)->toBeTrue()
        ->and($subscription->payment_method_id)->toBe($method->getKey());
});

it('treats a status answer without an error code, or an unknown payment id, as still unresolved', function (array|Closure $status): void {
    fakeClickChargeOutcome(['error_code' => 0, 'payment_id' => 5346, 'payment_status' => 1], $status);
    $user = User::factory()->create(['email_verified_at' => now()]);
    buyWithCard($user, outcomeCard($user))->assertOk();

    $this->travel(40)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect(PaymentIntent::query()->where('user_id', $user->getKey())->latest('id')->value('status'))->toBe('pending');
})->with([
    'no error code' => [['payment_status' => 1]],
    'payment id unknown to Click' => [fn () => clickAnswer(errorCode: -44, errorNote: 'Платеж не найден')],
]);

it('offers the saved-card checkout to nobody when the allowlist cannot be read', function (): void {
    config(['edugames.payments.click.recurring_user_ids' => 'owner']);
    $user = User::factory()->create(['email_verified_at' => now()]);

    $this->actingAs($user)->postJson(route('checkout.card.request', ['locale' => 'uz']), [
        'card_number' => '8600 1234 1234 1234',
        'expire_date' => '12/29',
    ])->assertNotFound();
});

it('tells the buyer the card lacks funds when Click refuses for that reason', function (array $payment): void {
    fakeClickChargeOutcome($payment);
    $user = User::factory()->create(['email_verified_at' => now()]);

    buyWithCard($user, outcomeCard($user))
        ->assertStatus(422)
        ->assertJsonPath('errors.payment_method.0.message', __('billing.errors.card_insufficient_funds'));
})->with([
    'error code' => [['error_code' => -5017, 'error_note' => 'Недостаточно средств на счете']],
    'payment status' => [['error_code' => 0, 'payment_id' => 5346, 'payment_status' => -5017]],
]);

it('keeps the generic refusal for any other Click decline', function (): void {
    fakeClickChargeOutcome(['error_code' => 0, 'payment_id' => 5346, 'payment_status' => -2046]);
    $user = User::factory()->create(['email_verified_at' => now()]);

    buyWithCard($user, outcomeCard($user))
        ->assertStatus(422)
        ->assertJsonPath('errors.payment_method.0.message', __('billing.errors.card_charge_failed'));
});

it('retires an earlier copy of the same card once it is verified again, here and at Click', function (): void {
    fakeClickChargeOutcome(['error_code' => 0, 'payment_id' => 5346, 'payment_status' => 2]);
    $user = User::factory()->create(['email_verified_at' => now()]);
    $old = outcomeCard($user);
    $old->forceFill(['card_number_masked' => '860012******1234', 'card_token' => 'TOK-OLD'])->save();
    $linked = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
        'status' => 'expired',
        'source' => 'payment',
        'payment_method_id' => $old->getKey(),
    ]);
    $new = PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-NEW',
        'card_number_masked' => '860012******1234',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_PENDING,
    ]);
    $other = outcomeCard($user);
    $other->forceFill(['card_number_masked' => '986011******3333'])->save();
    $sameDigitsNewExpiry = outcomeCard($user);
    $sameDigitsNewExpiry->forceFill(['card_number_masked' => '860012******1234', 'expires_at' => now()->addYears(3)])->save();
    $stranger = User::factory()->create();
    $strangersCard = outcomeCard($stranger);
    $strangersCard->forceFill(['card_number_masked' => '860012******1234', 'card_token' => 'TOK-STRANGER'])->save();

    app(App\Services\Billing\CheckoutService::class)->verifyCard($new, '123456');

    expect(PaymentMethod::query()->find($old->getKey()))->toBeNull()
        ->and(PaymentMethod::withTrashed()->find($old->getKey())->status)->toBe(PaymentMethod::STATUS_REMOVED)
        ->and($linked->fresh()->payment_method_id)->toBe($new->getKey())
        ->and($other->fresh()->status)->toBe(PaymentMethod::STATUS_ACTIVE)
        ->and($sameDigitsNewExpiry->fresh()->status)->toBe(PaymentMethod::STATUS_ACTIVE)
        ->and($strangersCard->fresh()->status)->toBe(PaymentMethod::STATUS_ACTIVE);

    Http::assertNotSent(fn ($request) => $request->method() === 'DELETE' && str_contains($request->url(), 'TOK-STRANGER'));

    Http::assertSent(fn ($request) => $request->method() === 'DELETE' && str_contains($request->url(), 'card_token/12345/TOK-OLD'));
    Http::assertNotSent(fn ($request) => $request->method() === 'DELETE' && str_contains($request->url(), 'TOK-NEW'));
});

it('switches auto-renew on with the surviving copy when a purchase made on a retired card is confirmed later', function (): void {
    fakeClickChargeOutcome(
        ['error_code' => 0, 'payment_id' => 5346, 'payment_status' => 1],
        clickAnswer(5346, 2),
    );
    $user = User::factory()->create(['email_verified_at' => now()]);
    $old = outcomeCard($user);
    buyWithCard($user, $old)->assertOk()->assertJsonPath('status', 'pending');

    $new = PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-AGAIN',
        'card_number_masked' => $old->card_number_masked,
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_PENDING,
    ]);
    app(App\Services\Billing\CheckoutService::class)->verifyCard($new, '123456');
    expect(PaymentMethod::query()->find($old->getKey()))->toBeNull();

    $this->travel(3)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    $subscription = Subscription::query()->where('user_id', $user->getKey())->where('source', 'payment')->firstOrFail();

    expect($subscription->auto_renew)->toBeTrue()
        ->and($subscription->payment_method_id)->toBe($new->getKey());
});

it('keeps a taken charge it cannot confirm for reconciliation and reports it only once', function (): void {
    fakeClickChargeOutcome(['error_code' => 0, 'payment_id' => 5346, 'payment_status' => 2], clickAnswer(5346, 2));
    $user = User::factory()->create(['email_verified_at' => now()]);
    $unavailable = true;
    App\Models\Payment::updating(function (App\Models\Payment $payment) use (&$unavailable): void {
        if ($unavailable && $payment->isDirty('status') && $payment->status === App\Enums\PaymentStatus::Paid) {
            throw new RuntimeException('activation store unavailable');
        }
    });

    buyWithCard($user, outcomeCard($user))->assertOk()->assertJsonPath('status', 'pending');

    $intent = PaymentIntent::query()->where('user_id', $user->getKey())->sole();
    $reported = fn (): int => App\Models\PaymentEvent::query()->where('event', App\Models\PaymentEvent::CARD_CHARGE_UNCONFIRMED)->count();

    expect($intent->metadata['charge_pending'] ?? false)->toBeTrue()
        ->and($reported())->toBe(1);

    $this->travel(40)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($reported())->toBe(1);

    $unavailable = false;
    $this->travel(40)->minutes();
    $this->artisan('billing:reconcile-card-charges')->assertExitCode(0);

    expect($intent->fresh()->status)->toBe('paid')
        ->and(paidSubscriptionCount($user))->toBe(1);
});
