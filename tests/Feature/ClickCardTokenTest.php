<?php

use App\Models\LegalDocumentVersion;
use App\Models\PaymentIntent;
use App\Models\PaymentMethod;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\UserConsent;
use App\Services\Legal\ConsentContext;
use App\Services\Legal\ConsentService;
use App\Support\LegalDocuments;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Queue;

uses(RefreshDatabase::class);

beforeEach(fn () => publishLegalArchive());

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    Queue::fake();

    config([
        'edugames.payments.click.recurring_enabled' => true,
        'edugames.payments.click.service_id' => '12345',
        'edugames.payments.click.merchant_id' => 'm-1',
        'edugames.payments.click.merchant_user_id' => 'muid',
        'edugames.payments.click.secret_key' => 'secret-key',
        'edugames.payments.click.card_api_url' => 'https://api.click.uz/v2/merchant/',
        'edugames.payments.click.recurring_max_failures' => 3,
        'edugames.payments.click.recurring_renew_before_days' => 1,
    ]);
});

// Register a single fake per test (Http::fake stubs accumulate, so the first match wins —
// we deliberately register exactly one payment outcome each time).
function fakeClickCard(int $paymentErrorCode = 0): void
{
    Http::fake([
        '*card_token/request' => Http::response([
            'card_token' => 'TOK-'.uniqid(),
            'phone_number' => '+9989******12',
            'error_code' => 0,
            'error_note' => 'Success',
        ]),
        '*card_token/verify' => Http::response([
            'card_number' => '860012******1234',
            'error_code' => 0,
            'error_note' => 'Success',
        ]),
        '*card_token/payment' => Http::response([
            'payment_id' => 987654,
            'payment_status' => 2,
            'error_code' => $paymentErrorCode,
            'error_note' => $paymentErrorCode === 0 ? 'Success' : 'Declined',
        ]),
        '*' => Http::response([], 200),
    ]);
}

function activeCard(User $user): PaymentMethod
{
    return PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-SAVED',
        'card_number_masked' => '**** **** **** 1234',
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => now(),
    ]);
}

it('registers a card without telling the requester where the code went, and stores no raw token', function (): void {
    fakeClickCard();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson(route('checkout.card.request', ['locale' => 'uz']), [
            'card_number' => '8600 1234 1234 1234',
            'expire_date' => '12/29',
        ])
        ->assertOk()
        ->assertJsonMissingPath('phone_masked')
        ->assertJsonPath('card_masked', '860012******1234');

    $method = PaymentMethod::query()->where('user_id', $user->getKey())->firstOrFail();
    expect($method->status)->toBe(PaymentMethod::STATUS_PENDING)
        ->and($method->card_type)->toBe('uzcard')
        ->and($method->phone_masked)->toBe('+9989******12');

    // Token is encrypted at rest — the raw column value is not the plaintext token.
    $raw = DB::table('payment_methods')->where('id', $method->getKey())->value('card_token');
    expect($raw)->not->toContain('TOK-')
        ->and($method->card_token)->toStartWith('TOK-');
});

it('classifies local Uzcard and Humo cards without persisting raw PANs', function (string $cardNumber, ?string $type, string $masked): void {
    fakeClickCard();
    $user = User::factory()->create();
    $digits = preg_replace('/\D/', '', $cardNumber);

    $this->actingAs($user)
        ->postJson(route('checkout.card.request', ['locale' => 'uz']), [
            'card_number' => $cardNumber,
            'expire_date' => '12/29',
        ])
        ->assertOk()
        ->assertJsonPath('card_masked', $masked);

    $method = PaymentMethod::query()->where('user_id', $user->getKey())->firstOrFail();
    $storedRow = json_encode(DB::table('payment_methods')->where('id', $method->getKey())->first());

    expect($method->card_type)->toBe($type)
        ->and($method->card_number_masked)->toBe($masked)
        ->and($storedRow)->not->toContain($digits)
        ->and($storedRow)->not->toContain($cardNumber);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'card_token/request')
        && $request['card_number'] === $digits
        && $request['expire_date'] === '1229');
})->with([
    'uzcard' => ['8600 1234 5678 9012', 'uzcard', '860012******9012'],
    'humo' => ['9860 1111 2222 3333', 'humo', '986011******3333'],
    'uzcard 561468' => ['5614 6800 0000 0001', 'uzcard', '561468******0001'],
]);

/*
 * The inverse of the four rows this dataset used to carry. O-119 (b), answered 2026-09-19: the Click
 * card-token merchant account is an Uzcard/Humo one, so every other scheme is refused here rather
 * than sent to Click to come back as the generic "card details were not accepted" — which told the
 * buyer nothing they could act on, and sent a PAN this rail can never charge to the provider first.
 */
it('refuses a card scheme the Click rail cannot charge, before the PAN leaves the server', function (string $cardNumber): void {
    fakeClickCard();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson(route('checkout.card.request', ['locale' => 'uz']), [
            'card_number' => $cardNumber,
            'expire_date' => '12/29',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('card_number')
        ->assertJsonPath('errors.card_number.0.message', __('billing.errors.card_scheme_unsupported'));

    expect(PaymentMethod::query()->withTrashed()->where('user_id', $user->getKey())->count())->toBe(0);

    // The refusal is local: nothing reached the provider, so the card number never left the server.
    Http::assertNothingSent();
})->with([
    'visa' => ['4111 1111 1111 1111'],
    'mastercard' => ['5555 5555 5555 4444'],
    'mastercard 2-series' => ['2223 0031 2200 3222'],
    // 56xx is outside Mastercard's 51-55 and was stored unknown rather than guessed into a scheme;
    // it is refused for the same reason the attributed ones are — it is not Uzcard or Humo.
    'unattributed 5-series' => ['5614 0000 0000 0001'],
]);

it('rejects malformed card details before contacting Click', function (array $payload, string $field): void {
    Http::fake();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson(route('checkout.card.request', ['locale' => 'uz']), $payload)
        ->assertStatus(422)
        ->assertJsonValidationErrors($field);

    Http::assertNothingSent();
})->with([
    'short pan' => [['card_number' => '8600 1234 1234 123', 'expire_date' => '12/29'], 'card_number'],
    'bad month' => [['card_number' => '8600 1234 1234 1234', 'expire_date' => '19/29'], 'expire_date'],
    'expired date' => [['card_number' => '9860 1111 2222 3333', 'expire_date' => '01/20'], 'expire_date'],
]);

/**
 * The phone Click returns is the SMS destination, so a token without one means no code was
 * sent and the OTP step can never succeed. The refusal fails closed: 422, and no pending
 * card row is left for the verify step to pick up.
 */
it('refuses a card token that carries no SMS destination and stores no card', function (array $body): void {
    Http::fake([
        '*card_token/request' => Http::response($body),
        '*' => Http::response([], 200),
    ]);
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson(route('checkout.card.request', ['locale' => 'uz']), [
            'card_number' => '9860 1111 2222 3333',
            'expire_date' => '12/29',
        ])
        ->assertStatus(422)
        ->assertJsonValidationErrors('expire_date')
        ->assertJsonMissingValidationErrors('card_number');

    expect(PaymentMethod::query()->withTrashed()->where('user_id', $user->getKey())->count())->toBe(0);
})->with([
    'phone key absent' => [['card_token' => 'TOK-NOPHONE', 'error_code' => 0, 'error_note' => 'Success']],
    'phone null' => [['card_token' => 'TOK-NOPHONE', 'phone_number' => null, 'error_code' => 0, 'error_note' => 'Success']],
    'phone blank' => [['card_token' => 'TOK-NOPHONE', 'phone_number' => '   ', 'error_code' => 0, 'error_note' => 'Success']],
]);

/*
 * The saved-card rail renews by itself and the checkout offers no control to decline it, so the
 * press that pays is the authorisation. That act leaves the same two records the international
 * rail leaves for its tick: a shared consent row naming the offer version, and the per-purchase
 * evidence on the intent, because the shared row only ever holds the first acceptance.
 */
it('records the renewal acceptance on the purchase that carries it', function (): void {
    fakeClickCard();
    $user = User::factory()->create(['email_verified_at' => now()]);
    $method = activeCard($user);
    $method->forceFill(['status' => PaymentMethod::STATUS_PENDING, 'verified_at' => null])->save();

    $this->actingAs($user)
        ->postJson(route('checkout.card.verify', ['locale' => 'uz']), [
            'method_id' => $method->getKey(),
            'sms_code' => '12345',
            'plan_code' => 'premium',
            'auto_renew' => true,
        ])
        ->assertOk();

    expect($user->consents()->count())->toBeGreaterThan(0);

    $intent = App\Models\PaymentIntent::query()->where('user_id', $user->getKey())->latest('id')->firstOrFail();
    $acceptance = $intent->metadata['renewal_terms_acceptance'] ?? null;

    expect($acceptance)->not->toBeNull()
        ->and($acceptance['accepted_via'])->toBe('checkout_card_auto_renew')
        ->and($acceptance['locale'])->toBe('uz')
        ->and($acceptance['documents'] ?? [])->not->toBeEmpty();
});

/*
 * QA-01: the refusal is a business one and must reach the buyer as one. `toggleAutoRenew()` already
 * answered `billing.errors.recurring_temporarily_unavailable`; this branch let the throw escape as a 500 with
 * the buyer's money still theirs but no way to act on the page.
 */
it('refuses the renewing purchase without a 500 when the offer snapshot is missing', function (): void {
    fakeClickCard();
    $user = User::factory()->create(['email_verified_at' => now()]);
    $method = activeCard($user);
    $method->forceFill(['status' => PaymentMethod::STATUS_PENDING, 'verified_at' => null])->save();

    LegalDocumentVersion::query()->where('document', 'offer')->delete();

    $this->actingAs($user)
        ->postJson(route('checkout.card.verify', ['locale' => 'uz']), [
            'method_id' => $method->getKey(),
            'sms_code' => '12345',
            'plan_code' => 'premium',
            'auto_renew' => true,
        ])
        ->assertStatus(422)
        ->assertJsonPath('errors.auto_renew.0.message', __('billing.errors.recurring_temporarily_unavailable'));

    expect(App\Models\PaymentIntent::query()->where('user_id', $user->getKey())->count())->toBe(0);
});

it('enables auto-renew and records its acceptance on every card purchase, whatever the request says', function (array $extra): void {
    fakeClickCard();
    $user = User::factory()->create(['email_verified_at' => now()]);
    $method = activeCard($user);
    $method->forceFill(['status' => PaymentMethod::STATUS_PENDING, 'verified_at' => null])->save();

    $this->actingAs($user)
        ->postJson(route('checkout.card.verify', ['locale' => 'uz']), [
            'method_id' => $method->getKey(),
            'sms_code' => '12345',
            'plan_code' => 'premium',
        ] + $extra)
        ->assertOk();

    $subscription = Subscription::query()->where('user_id', $user->getKey())->where('status', 'active')->firstOrFail();
    $intent = App\Models\PaymentIntent::query()->where('user_id', $user->getKey())->latest('id')->firstOrFail();

    expect($subscription->auto_renew)->toBeTrue()
        ->and($subscription->payment_method_id)->toBe($method->getKey())
        ->and($intent->metadata['renewal_terms_acceptance']['accepted_via'] ?? null)->toBe('checkout_card_auto_renew');
})->with([
    'opted out' => [['auto_renew' => false]],
    'key omitted' => [[]],
]);

it('verifies the SMS code, charges the card and enables auto-renew', function (): void {
    fakeClickCard();
    $user = User::factory()->create(['email_verified_at' => now()]);
    $method = activeCard($user);
    $method->forceFill(['status' => PaymentMethod::STATUS_PENDING, 'verified_at' => null])->save();

    $this->actingAs($user)
        ->postJson(route('checkout.card.verify', ['locale' => 'uz']), [
            'method_id' => $method->getKey(),
            'sms_code' => '12345',
            'plan_code' => 'premium',
            'auto_renew' => true,
        ])
        ->assertOk()
        ->assertJsonPath('status', 'paid');

    $method->refresh();
    expect($method->status)->toBe(PaymentMethod::STATUS_ACTIVE)
        ->and($method->verified_at)->not->toBeNull();

    $subscription = Subscription::query()->where('user_id', $user->getKey())->where('status', 'active')->firstOrFail();
    expect($subscription->auto_renew)->toBeTrue()
        ->and($subscription->payment_method_id)->toBe($method->getKey());

    expect(DB::table('payments')->where('user_id', $user->getKey())->where('status', 'paid')->count())->toBe(1);

    Http::assertSent(fn ($request) => str_contains($request->url(), 'card_token/payment')
        && $request['service_id'] === 12345);
});

it('fails cleanly and grants nothing when the card charge is declined', function (): void {
    fakeClickCard(paymentErrorCode: -5);
    $user = User::factory()->create(['email_verified_at' => now()]);
    $method = activeCard($user);

    $this->actingAs($user)
        ->postJson(route('checkout.card.verify', ['locale' => 'uz']), [
            'method_id' => $method->getKey(),
            'sms_code' => '12345',
            'plan_code' => 'premium',
            'auto_renew' => true,
        ])
        ->assertStatus(422);

    expect(Subscription::query()->where('user_id', $user->getKey())->where('status', 'active')->count())->toBe(0)
        ->and(DB::table('payments')->where('user_id', $user->getKey())->where('status', 'paid')->count())->toBe(0);
});

it('hides the card endpoints when recurring billing is disabled', function (): void {
    config(['edugames.payments.click.recurring_enabled' => false]);
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson(route('checkout.card.request', ['locale' => 'uz']), [
            'card_number' => '8600 1234 1234 1234',
            'expire_date' => '12/29',
        ])
        ->assertNotFound();
});

it('auto-charges subscriptions that are due for renewal', function (): void {
    fakeClickCard();
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $method = activeCard($user);

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $now->copy()->subMonth(),
        'ends_at' => $now->copy()->addHours(12),
        'current_period_starts_at' => $now->copy()->subMonth(),
        'current_period_ends_at' => $now->copy()->addHours(12),
        'auto_renew' => true,
        'payment_method_id' => $method->getKey(),
        // `linkAutoRenew()` writes the saved card and the amount its renewal may take in one
        // statement, so a row that carries the card and no amount is a state production cannot
        // reach; the sweep refuses it rather than charging the current price.
        'renewal_amount_minor' => Plan::query()->where('code', 'plus')->value('price_minor'),
    ]);

    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    $subscription->refresh();
    expect($subscription->current_period_ends_at->greaterThan($now->copy()->addHours(12)))->toBeTrue()
        ->and($subscription->auto_renew_failures)->toBe(0);
    expect(DB::table('payments')->where('user_id', $user->getKey())->where('status', 'paid')->count())->toBe(1);
});

/**
 * Refund §1: a refunded automatic renewal returns that cycle only and the subscription continues.
 * `RefundRules` reads that from the intent's `renewal_origin` marker, so the saved-card sweep
 * must write it exactly as the provider-origin rail does.
 */
it('marks a saved-card renewal as automatic so refunding it keeps the subscription', function (): void {
    fakeClickCard();
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $method = activeCard($user);

    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $now->copy()->subMonth(),
        'ends_at' => $now->copy()->addHours(12),
        'current_period_starts_at' => $now->copy()->subMonth(),
        'current_period_ends_at' => $now->copy()->addHours(12),
        'auto_renew' => true,
        'payment_method_id' => $method->getKey(),
        'renewal_amount_minor' => (int) $plan->price_minor,
    ]);

    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    $payment = App\Models\Payment::query()->where('user_id', $user->getKey())->where('status', 'paid')->sole();

    expect(App\Services\Billing\RefundRules::isAutomaticRenewal($payment))->toBeTrue()
        ->and(App\Services\Billing\RefundRules::refundEndsSubscription($payment))->toBeFalse();
});

it('skips a renewal whose billing period is already claimed by another worker', function (): void {
    fakeClickCard();
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $method = activeCard($user);
    $periodEnd = $now->copy()->addHours(12);

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $now->copy()->subMonth(),
        'ends_at' => $periodEnd,
        'current_period_starts_at' => $now->copy()->subMonth(),
        'current_period_ends_at' => $periodEnd,
        'auto_renew' => true,
        'payment_method_id' => $method->getKey(),
        // `linkAutoRenew()` writes the saved card and the amount its renewal may take in one
        // statement, so a row that carries the card and no amount is a state production cannot
        // reach; the sweep refuses it rather than charging the current price.
        'renewal_amount_minor' => Plan::query()->where('code', 'plus')->value('price_minor'),
    ]);
    $subscription->forceFill([
        'renewal_claimed_period' => $periodEnd->format('Y-m-d H:i:s'),
        'renewal_claimed_at' => $now->copy()->subMinutes(5),
    ])->save();

    expect(app(App\Services\Billing\CheckoutService::class)->chargeRenewal($subscription))->toBeFalse();

    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'card_token/payment'));
    expect(DB::table('payments')->where('user_id', $user->getKey())->count())->toBe(0);
});

it('renews at most once when the same due subscription is charged twice in a row', function (): void {
    fakeClickCard();
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $method = activeCard($user);

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $now->copy()->subMonth(),
        'ends_at' => $now->copy()->addHours(12),
        'current_period_starts_at' => $now->copy()->subMonth(),
        'current_period_ends_at' => $now->copy()->addHours(12),
        'auto_renew' => true,
        'payment_method_id' => $method->getKey(),
        // `linkAutoRenew()` writes the saved card and the amount its renewal may take in one
        // statement, so a row that carries the card and no amount is a state production cannot
        // reach; the sweep refuses it rather than charging the current price.
        'renewal_amount_minor' => Plan::query()->where('code', 'plus')->value('price_minor'),
    ]);

    $checkout = app(App\Services\Billing\CheckoutService::class);

    // Second call operates on the stale pre-renewal model, as a duplicated
    // command run (or second worker) would.
    expect($checkout->chargeRenewal($subscription))->toBeTrue()
        ->and($checkout->chargeRenewal($subscription))->toBeFalse();

    expect(DB::table('payments')->where('user_id', $user->getKey())->where('status', 'paid')->count())->toBe(1);
});

it('never charges a payment method owned by a different user and disables auto-renew', function (): void {
    fakeClickCard();
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $owner = User::factory()->create(['email_verified_at' => now()]);
    $victim = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $foreignMethod = activeCard($victim);

    $subscription = Subscription::query()->create([
        'user_id' => $owner->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $now->copy()->subMonth(),
        'ends_at' => $now->copy()->addHours(12),
        'current_period_starts_at' => $now->copy()->subMonth(),
        'current_period_ends_at' => $now->copy()->addHours(12),
        'auto_renew' => true,
        'payment_method_id' => $foreignMethod->getKey(),
    ]);

    expect(app(App\Services\Billing\CheckoutService::class)->chargeRenewal($subscription))->toBeFalse();

    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'card_token/payment'));
    $subscription->refresh();
    expect($subscription->auto_renew)->toBeFalse()
        ->and(DB::table('payments')->where('user_id', $owner->getKey())->count())->toBe(0);
});

it('refuses to re-charge a stale claim that still has an unresolved renewal intent', function (): void {
    fakeClickCard();
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $method = activeCard($user);
    $periodEnd = $now->copy()->addHours(12);
    $periodKey = $periodEnd->format('Y-m-d H:i:s');

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $now->copy()->subMonth(),
        'ends_at' => $periodEnd,
        'current_period_starts_at' => $now->copy()->subMonth(),
        'current_period_ends_at' => $periodEnd,
        'auto_renew' => true,
        'payment_method_id' => $method->getKey(),
        // `linkAutoRenew()` writes the saved card and the amount its renewal may take in one
        // statement, so a row that carries the card and no amount is a state production cannot
        // reach; the sweep refuses it rather than charging the current price.
        'renewal_amount_minor' => Plan::query()->where('code', 'plus')->value('price_minor'),
    ]);
    // A worker crashed after (possibly) charging the card: stale claim + open intent.
    $subscription->forceFill([
        'renewal_claimed_period' => $periodKey,
        'renewal_claimed_at' => $now->copy()->subHours(7),
    ])->save();
    App\Models\PaymentIntent::query()->create([
        'public_id' => 'RENEWAL-CRASHED-000000000001',
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'amount_minor' => 10000,
        'currency' => 'UZS',
        'status' => 'pending',
        'metadata' => [
            'renewal_subscription_id' => $subscription->getKey(),
            'renewal_period' => $periodKey,
        ],
        'expires_at' => now()->addHour(),
    ]);

    expect(app(App\Services\Billing\CheckoutService::class)->chargeRenewal($subscription))->toBeFalse();

    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'card_token/payment'));
});

it('disables auto-renew after reaching the failure ceiling', function (): void {
    config(['edugames.payments.click.recurring_max_failures' => 1]);
    fakeClickCard(paymentErrorCode: -5);

    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $method = activeCard($user);

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $now->copy()->subMonth(),
        'ends_at' => $now->copy()->addHours(12),
        'current_period_starts_at' => $now->copy()->subMonth(),
        'current_period_ends_at' => $now->copy()->addHours(12),
        'auto_renew' => true,
        'payment_method_id' => $method->getKey(),
        // `linkAutoRenew()` writes the saved card and the amount its renewal may take in one
        // statement, so a row that carries the card and no amount is a state production cannot
        // reach; the sweep refuses it rather than charging the current price.
        'renewal_amount_minor' => Plan::query()->where('code', 'plus')->value('price_minor'),
    ]);

    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    $subscription->refresh();
    expect($subscription->auto_renew)->toBeFalse()
        ->and($subscription->auto_renew_failures)->toBe(1);
});

it('removes a saved card and disables its auto-renew, scoped to the owner', function (): void {
    fakeClickCard();
    $owner = User::factory()->create();
    $intruder = User::factory()->create();
    $method = activeCard($owner);

    Subscription::query()->create([
        'user_id' => $owner->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
        'status' => 'active',
        'source' => 'payment',
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addMonth(),
        'auto_renew' => true,
        'payment_method_id' => $method->getKey(),
        // `linkAutoRenew()` writes the saved card and the amount its renewal may take in one
        // statement, so a row that carries the card and no amount is a state production cannot
        // reach; the sweep refuses it rather than charging the current price.
        'renewal_amount_minor' => Plan::query()->where('code', 'plus')->value('price_minor'),
    ]);

    $path = '/uz/payments/cards/'.$method->getKey();

    // 404, not 403: a foreign card id and an id that was never issued answer the same way, so
    // the endpoint is not an existence oracle over a sequential column.
    $this->actingAs($intruder)->delete($path)->assertNotFound();
    $this->actingAs($intruder)->delete('/uz/payments/cards/'.($method->getKey() + 9_000))->assertNotFound();

    $this->actingAs($owner)->delete($path)->assertRedirect();

    expect(PaymentMethod::query()->find($method->getKey()))->toBeNull();
    $subscription = Subscription::query()->where('user_id', $owner->getKey())->firstOrFail();
    expect($subscription->auto_renew)->toBeFalse()
        ->and($subscription->payment_method_id)->toBeNull();
});

it('lets the owner toggle auto-renew off and back on', function (): void {
    $user = User::factory()->create();
    $method = activeCard($user);

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
        'status' => 'active',
        'source' => 'payment',
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addMonth(),
        'auto_renew' => true,
        'payment_method_id' => $method->getKey(),
        // `linkAutoRenew()` writes the saved card and the amount its renewal may take in one
        // statement, so a row that carries the card and no amount is a state production cannot
        // reach; the sweep refuses it rather than charging the current price.
        'renewal_amount_minor' => Plan::query()->where('code', 'plus')->value('price_minor'),
    ]);

    $base = '/uz/payments/subscriptions/'.$subscription->getKey().'/auto-renew';

    $this->actingAs($user)->patch($base, ['auto_renew' => '0'])->assertRedirect();
    expect($subscription->fresh()->auto_renew)->toBeFalse();

    $this->actingAs($user)->patch($base, ['auto_renew' => '1'])->assertRedirect();
    expect($subscription->fresh()->auto_renew)->toBeTrue();

    // A different user cannot toggle it, and learns nothing from trying: a foreign subscription
    // id and one that does not exist answer the same 404.
    $intruder = User::factory()->create();
    $this->actingAs($intruder)->patch($base, ['auto_renew' => '0'])->assertNotFound();
    $this->actingAs($intruder)
        ->patch('/uz/payments/subscriptions/'.($subscription->getKey() + 9_000).'/auto-renew', ['auto_renew' => '0'])
        ->assertNotFound();
});

/**
 * CR-06: the provider's refusal to drop a token was swallowed, leaving a chargeable token
 * at Click with no trace here. The local removal still happens; the refusal is logged by
 * identifiers only, never the token.
 */
it('logs a provider token delete refusal while still removing the card locally', function (): void {
    Http::fake(['*card_token/*' => Http::response(['error_code' => -1, 'error_note' => 'Refused'], 500)]);
    Log::spy();
    $owner = User::factory()->create();
    $method = activeCard($owner);

    $this->actingAs($owner)->delete('/uz/payments/cards/'.$method->getKey())->assertRedirect();

    expect(PaymentMethod::query()->find($method->getKey()))->toBeNull();
    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'billing.payment_method.provider_delete_failed'
            && ($context['payment_method_id'] ?? null) === (int) $method->getKey()
            && ($context['user_id'] ?? null) === (int) $owner->getKey()
            && ! in_array('TOK-SAVED', $context, true))
        ->once();
});

/*
 * SEC-02: the shared consent row is written once per version, and after `consents:backfill` every
 * imported account already holds the offer at the version in force, so on this rail the intent is
 * the only evidence the buyer authorised a repeating charge. Evidence of an authorisation written
 * after the money moves cannot show the authorisation preceded it.
 */
it('carries the renewal acceptance on the intent before the card is charged', function (): void {
    fakeClickCard(-5017);
    $user = User::factory()->create();

    // The offer row already exists, exactly as it does for a backfilled account, so the shared
    // consent write below is a no-op and the intent is the only place the act can land.
    app(ConsentService::class)->recordAcceptance(
        $user,
        new ConsentContext('registration', 'uz', null, null, ['offer']),
    );
    $before = UserConsent::query()->where('user_id', $user->getKey())->count();

    $method = activeCard($user);

    // The charge is declined, so nothing after it runs. The evidence still has to be there.
    $this->actingAs($user)
        ->postJson(route('checkout.card.verify', ['locale' => 'uz']), [
            'method_id' => $method->getKey(),
            'sms_code' => '1234',
            'plan_code' => 'plus',
            'auto_renew' => true,
        ])
        ->assertStatus(422);

    $intent = PaymentIntent::query()->where('user_id', $user->getKey())->latest('id')->firstOrFail();
    $acceptance = $intent->metadata['renewal_terms_acceptance'] ?? null;

    expect($intent->status)->toBe('failed')
        ->and($acceptance)->toBeArray()
        ->and($acceptance['accepted_via'] ?? null)->toBe('checkout_card_auto_renew')
        ->and($acceptance['documents']['offer'] ?? null)->toBe(LegalDocuments::version('offer'))
        ->and(UserConsent::query()->where('user_id', $user->getKey())->count())->toBe($before);
});

/*
 * DB-03: `auto_renew = true` with no recorded amount is a state `chargeRenewal()` refuses every
 * night while the buyer reads "Auto-renew on". The admin plan change is the path that produces it.
 */
it('refuses to switch auto-renew on over a subscription with no agreed amount', function (): void {
    $user = User::factory()->create();
    $method = activeCard($user);

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
        'status' => 'active',
        'source' => 'payment',
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addMonth(),
        'auto_renew' => false,
        'payment_method_id' => $method->getKey(),
        'renewal_amount_minor' => null,
    ]);

    $this->actingAs($user)
        ->patch('/uz/payments/subscriptions/'.$subscription->getKey().'/auto-renew', ['auto_renew' => '1'])
        ->assertRedirect()
        ->assertSessionHas('error', __('billing.cards.auto_renew_no_amount'));

    expect($subscription->fresh()->auto_renew)->toBeFalse();
});

/*
 * SEC-03: re-enabling from the history page resumes scheduled charges, which is its own
 * authorisation and takes the same acceptance the purchase took — including its refusal when the
 * offer has no published snapshot.
 */
it('records the acceptance that resumes scheduled charges, and refuses without the archive', function (): void {
    $user = User::factory()->create();
    $method = activeCard($user);

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
        'status' => 'active',
        'source' => 'payment',
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addMonth(),
        'auto_renew' => false,
        'payment_method_id' => $method->getKey(),
        'renewal_amount_minor' => Plan::query()->where('code', 'plus')->value('price_minor'),
    ]);

    $path = '/uz/payments/subscriptions/'.$subscription->getKey().'/auto-renew';

    $this->actingAs($user)->patch($path, ['auto_renew' => '1'])->assertRedirect();

    expect($subscription->fresh()->auto_renew)->toBeTrue()
        ->and(UserConsent::query()
            ->where('user_id', $user->getKey())
            ->where('document', 'offer')
            ->where('accepted_via', 'checkout_card_auto_renew')
            ->exists())->toBeTrue();

    $this->actingAs($user)->patch($path, ['auto_renew' => '0'])->assertRedirect();

    // With the archive gone the act has no recoverable text, so the switch refuses instead of
    // resuming charges against a snapshot nobody can produce.
    LegalDocumentVersion::query()->delete();

    $this->actingAs($user)->patch($path, ['auto_renew' => '1'])
        ->assertRedirect()
        ->assertSessionHas('error', __('billing.errors.recurring_temporarily_unavailable'));

    expect($subscription->fresh()->auto_renew)->toBeFalse();
});

/*
 * SEC-01: an abandoned SMS step leaves an encrypted token nobody can see — the history page lists
 * active cards only — and nothing else would ever delete it here or at Click.
 */
it('sweeps cards whose SMS step was abandoned, and deletes their token at Click', function (): void {
    fakeClickCard();
    $user = User::factory()->create();

    $stale = PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-ABANDONED',
        'card_number_masked' => '**** **** **** 4444',
        'status' => PaymentMethod::STATUS_PENDING,
    ]);
    $stale->forceFill(['created_at' => now()->subHours(3)])->save();

    $fresh = PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-IN-FLIGHT',
        'card_number_masked' => '**** **** **** 5555',
        'status' => PaymentMethod::STATUS_PENDING,
    ]);

    $verified = activeCard($user);

    $this->artisan('billing:sweep-pending-cards')->assertSuccessful();

    expect(PaymentMethod::query()->find($stale->getKey()))->toBeNull()
        ->and(PaymentMethod::query()->find($fresh->getKey()))->not->toBeNull()
        ->and(PaymentMethod::query()->find($verified->getKey()))->not->toBeNull();

    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
        && str_contains($request->url(), 'TOK-ABANDONED'));
    Http::assertNotSent(fn ($request): bool => str_contains($request->url(), 'TOK-IN-FLIGHT'));
});

/*
 * SEC-01, the other half: the SMS-destination refusal throws before any local row exists, so the
 * token Click has already issued would be stranded there with nothing left pointing at it.
 */
it('deletes the token at Click when the SMS destination refusal discards it', function (): void {
    Http::fake([
        '*card_token/request' => Http::response(['card_token' => 'TOK-NOPHONE', 'error_code' => 0, 'error_note' => 'Success']),
        '*' => Http::response([], 200),
    ]);
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson(route('checkout.card.request', ['locale' => 'uz']), [
            'card_number' => '9860 1111 2222 3333',
            'expire_date' => '12/29',
        ])
        ->assertStatus(422);

    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE'
        && str_contains($request->url(), 'TOK-NOPHONE'));
});

/*
 * SEC-05: the registration path has just handled a raw PAN, and the provider's free text is
 * unbounded. The sibling refusal above it logs the code alone; this one now does too.
 */
it('keeps the provider note out of the log on the path that handled the PAN', function (): void {
    Http::fake([
        // `error_code` 0 with a token and no phone is the one shape that reaches the branch under
        // test; a non-zero code is refused earlier, by the sibling that already logged the code alone.
        '*card_token/request' => Http::response([
            'card_token' => 'TOK-NOPHONE',
            'error_code' => 0,
            'error_note' => 'card 9860111122223333 expiry 12/29 rejected',
        ]),
        '*' => Http::response([], 200),
    ]);
    Log::spy();
    $user = User::factory()->create();

    $this->actingAs($user)
        ->postJson(route('checkout.card.request', ['locale' => 'uz']), [
            'card_number' => '9860 1111 2222 3333',
            'expire_date' => '12/29',
        ])
        ->assertStatus(422);

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'billing.card_token.sms_destination_missing'
            && ! array_key_exists('error_note', $context)
            && ($context['error_code'] ?? null) === 0);
});

/*
 * UI-04: with the rail off, or with a card that pays for no subscription, the row hid both the
 * badge and the toggle and left only a Remove button. Every other state in that row names its
 * reason; this one said nothing at all.
 */
it('names the reason a saved card offers no auto-renew control', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    activeCard($user);

    // A card with no subscription behind it, on a rail that is on.
    $this->actingAs($user)
        ->get('/uz/payments')
        ->assertOk()
        ->assertSee(__('billing.cards.no_subscription'))
        ->assertDontSee(__('billing.errors.recurring_unavailable'));

    // And the same row with the rail off, which is how it ships before the owner's flip (O-117).
    config(['edugames.payments.click.recurring_enabled' => false]);

    $this->actingAs($user)
        ->get('/uz/payments')
        ->assertOk()
        ->assertSee(__('billing.errors.recurring_unavailable'))
        ->assertDontSee(__('billing.cards.no_subscription'));
});

/**
 * ARCH-10 (`2026-09-25-qa-02.md` QA-01): the claim is a compare-and-set, so a second worker that
 * claims the period between this worker's read and its write wins, and this one charges nothing.
 * The listener plays that worker: it writes a claim right after the locked read returns.
 */
it('charges nothing when another worker claims the period between the read and the claim', function (): void {
    fakeClickCard();
    $now = Carbon::parse('2026-06-15 12:00:00');
    $this->travelTo($now);

    $user = User::factory()->create(['email_verified_at' => now()]);
    $method = activeCard($user);

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => Plan::query()->where('code', 'plus')->value('id'),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => $now->copy()->subMonth(),
        'ends_at' => $now->copy()->addHours(12),
        'current_period_starts_at' => $now->copy()->subMonth(),
        'current_period_ends_at' => $now->copy()->addHours(12),
        'auto_renew' => true,
        'payment_method_id' => $method->getKey(),
        'renewal_amount_minor' => Plan::query()->where('code', 'plus')->value('price_minor'),
    ]);

    $armed = true;
    DB::listen(function ($query) use (&$armed, $subscription): void {
        if (! $armed || ! str_starts_with(strtolower($query->sql), 'select') || ! str_contains($query->sql, '"subscriptions"')) {
            return;
        }

        if (DB::transactionLevel() < 1) {
            return;
        }

        $armed = false;
        DB::table('subscriptions')->where('id', $subscription->getKey())->update([
            'renewal_claimed_period' => 'claimed-by-another-worker',
            'renewal_claimed_at' => now(),
        ]);
    });

    expect(app(App\Services\Billing\CheckoutService::class)->chargeRenewal($subscription))->toBeFalse();

    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'card_token/payment'));
});

/**
 * SEC-01 of the independent security pass: `renewalQuote()` rewrites the total from the frozen
 * `subscriptions.renewal_amount_minor`, so the floor has to reach that figure as well — the
 * unattended charge is the one path with no buyer present to report a `-5`.
 */
it('floors the frozen renewal amount, so an unattended charge stays payable', function (): void {
    fakeClickCard();
    $this->travelTo(Carbon::parse('2026-11-25 12:00:00'));

    $user = User::factory()->create(['email_verified_at' => now()]);
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();
    $method = activeCard($user);

    Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => 'active',
        'source' => 'payment',
        'starts_at' => now()->subMonth(),
        'ends_at' => now()->addHours(12),
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addHours(12),
        'auto_renew' => true,
        'payment_method_id' => $method->getKey(),
        'renewal_amount_minor' => 9_519_899,
    ]);

    $this->artisan('billing:charge-renewals')->assertExitCode(0);

    $intent = App\Models\PaymentIntent::query()->where('user_id', $user->getKey())->sole();

    expect((int) $intent->amount_minor)->toBe(9_519_800)
        ->and((int) $intent->amount_minor % 100)->toBe(0)
        ->and((int) data_get($intent->metadata, 'amount_after_minor'))->toBe(9_519_800);
});

function savedCardMasked(User $user, string $masked): PaymentMethod
{
    return PaymentMethod::query()->create([
        'user_id' => $user->getKey(),
        'provider' => 'click_card',
        'card_token' => 'TOK-'.$masked,
        'card_number_masked' => $masked,
        'card_type' => 'uzcard',
        'status' => PaymentMethod::STATUS_ACTIVE,
        'verified_at' => now(),
    ]);
}

it('refuses a further card number once the account has sent as many as the limit allows', function (): void {
    fakeClickCard();
    config(['edugames.payments.click.recurring_card_limit' => 2]);
    $user = User::factory()->create();
    savedCardMasked($user, '860011******1111');
    savedCardMasked($user, '860022******2222');

    $this->actingAs($user)
        ->postJson(route('checkout.card.request', ['locale' => 'uz']), [
            'card_number' => '8600 3333 3333 3333',
            'expire_date' => '12/29',
        ])
        ->assertStatus(422)
        ->assertJsonPath('errors.card_number.0.message', __('billing.errors.card_limit_reached'));

    // The refusal is the point: the provider is never asked, so no stranger is texted a code.
    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'card_token/request'));
    expect(PaymentMethod::withTrashed()->where('user_id', $user->getKey())->count())->toBe(2);
});

it('still accepts a card number the account has already sent when the limit is reached', function (): void {
    fakeClickCard();
    config(['edugames.payments.click.recurring_card_limit' => 2]);
    $user = User::factory()->create();
    savedCardMasked($user, '860011******1111');
    savedCardMasked($user, '860022******2222');

    $this->actingAs($user)
        ->postJson(route('checkout.card.request', ['locale' => 'uz']), [
            'card_number' => '8600 1100 0011 1111',
            'expire_date' => '12/29',
        ])
        ->assertOk()
        ->assertJsonPath('card_masked', '860011******1111');
});

it('counts a removed card against the limit', function (): void {
    fakeClickCard();
    config(['edugames.payments.click.recurring_card_limit' => 2]);
    $user = User::factory()->create();
    savedCardMasked($user, '860011******1111');
    savedCardMasked($user, '860022******2222')->delete();

    $this->actingAs($user)
        ->postJson(route('checkout.card.request', ['locale' => 'uz']), [
            'card_number' => '8600 3333 3333 3333',
            'expire_date' => '12/29',
        ])
        ->assertStatus(422);

    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'card_token/request'));
});

it('refuses a parallel submission while the account is already registering a card', function (): void {
    fakeClickCard();
    config(['edugames.payments.click.recurring_card_limit' => 8]);
    $user = User::factory()->create();
    $lock = Cache::lock('billing.card-register:'.$user->getKey(), 60);

    expect($lock->get())->toBeTrue();

    try {
        $this->actingAs($user)
            ->postJson(route('checkout.card.request', ['locale' => 'uz']), [
                'card_number' => '8600 3333 3333 3333',
                'expire_date' => '12/29',
            ])
            ->assertStatus(422)
            ->assertJsonPath('errors.card_number.0.message', __('billing.errors.card_registration_in_progress'));
    } finally {
        $lock->release();
    }

    Http::assertNotSent(fn ($request) => str_contains($request->url(), 'card_token/request'));
    expect(PaymentMethod::withTrashed()->where('user_id', $user->getKey())->count())->toBe(0);
});

function clickCardConfigWithLimitEnv(?string $value): array
{
    $key = 'CLICK_RECURRING_CARD_LIMIT';
    $saved = [$_SERVER[$key] ?? null, $_ENV[$key] ?? null, getenv($key)];

    unset($_SERVER[$key], $_ENV[$key]);
    putenv($key);

    if ($value !== null) {
        $_SERVER[$key] = $value;
        $_ENV[$key] = $value;
        putenv($key.'='.$value);
    }

    try {
        return require config_path('edugames.php');
    } finally {
        unset($_SERVER[$key], $_ENV[$key]);
        putenv($key);

        if ($saved[0] !== null) {
            $_SERVER[$key] = $saved[0];
        }

        if ($saved[1] !== null) {
            $_ENV[$key] = $saved[1];
        }

        if ($saved[2] !== false) {
            putenv($key.'='.$saved[2]);
        }
    }
}

it('reads the card ceiling from the environment without collapsing to one card', function (?string $value, int $limit): void {
    expect(data_get(clickCardConfigWithLimitEnv($value), 'payments.click.recurring_card_limit'))->toBe($limit);
})->with([
    'unset' => [null, 8],
    'blank' => ['', 8],
    'spaces' => ['   ', 8],
    'junk' => ['many', 8],
    'numeric' => ['3', 3],
    'zero' => ['0', 1],
]);

it('treats a coded answer to a card removal as a refusal and logs the code without the card', function (array $answer, int $status, array $logged): void {
    Http::fake(['*' => Http::response($answer, $status)]);
    config()->set('logging.channels.card_removal_capture', ['driver' => 'monolog', 'handler' => Monolog\Handler\NullHandler::class, 'level' => 'debug']);
    Log::setDefaultDriver('card_removal_capture');
    $warnings = [];
    Event::listen(function (Illuminate\Log\Events\MessageLogged $entry) use (&$warnings): void {
        $warnings[$entry->message] = $entry->context;
    });
    $user = User::factory()->create();
    $card = activeCard($user);
    $token = $card->card_token;

    $this->actingAs($user)
        ->delete(route('payments.cards.destroy', ['locale' => 'uz', 'card' => $card->getKey()]))
        ->assertRedirect()
        ->assertSessionHas('success');

    Http::assertSent(fn ($request): bool => $request->method() === 'DELETE' && str_contains($request->url(), $token));
    expect(PaymentMethod::query()->find($card->getKey()))->toBeNull();

    expect($warnings['billing.card_token.delete_refused'] ?? [])->toBe($logged)
        ->and(array_key_exists('billing.payment_method.provider_delete_failed', $warnings))->toBe($logged !== [])
        ->and((string) json_encode($warnings))->not->toContain($token)->not->toContain('card note');
})->with([
    'refused with a code' => [['error_code' => -301, 'error_note' => 'card note'], 200, ['error_code' => -301, 'http_status' => 200]],
    'refused by status alone' => [[], 503, ['error_code' => -1, 'http_status' => 503]],
    'refused by status against a zero code' => [['error_code' => 0], 503, ['error_code' => 0, 'http_status' => 503]],
    'accepted with a zero code' => [['error_code' => 0], 200, []],
    'accepted without a code' => [[], 200, []],
]);
