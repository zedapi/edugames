<?php

use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

use function Pest\Laravel\postJson;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);

    config([
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.secret_key' => 'click-secret',
        'edugames.payments.click.allowed_ips' => [],
    ]);
    activeLocalPaymentProviders();
});

/**
 * A period whose remainder does not divide its length leaves a credit carrying tiyin on every
 * rail that can hold them. Production refused exactly this shape — intent 399 of 2026-11-25,
 * 192 447.54 soum, answered `-5` because Click's `Prepare` carried 192 448.
 */
function clickTiyinUpgrade(): array
{
    Carbon::setTestNow('2026-11-25 12:00:00');

    $user = User::factory()->create([
        'email_verified_at' => now(),
        'username' => 'click_'.Str::lower(Str::random(8)),
    ]);
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();
    $vip = Plan::query()->where('code', 'vip')->firstOrFail();

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $premium->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subDays(10),
        'ends_at' => now()->addDays(20)->addHour(),
        'current_period_starts_at' => now()->subDays(10),
        'current_period_ends_at' => now()->addDays(20)->addHour(),
    ]);

    Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $premium->getKey(),
        'subscription_id' => $subscription->getKey(),
        'amount_minor' => (int) $premium->price_minor,
        'currency' => 'UZS',
        'status' => 'paid',
        'paid_at' => now()->subDays(10),
        'is_synthetic' => false,
    ]);

    return [$user, $vip];
}

it('quotes a click upgrade in whole soum, so no line of it carries tiyin', function (string $provider): void {
    [$user, $vip] = clickTiyinUpgrade();

    $quote = app(CheckoutService::class)->quote($vip, $user, null, $provider);

    expect($quote['change_type'])->toBe('upgrade')
        ->and($quote['proration_credit_minor'])->toBeGreaterThan(0)
        ->and($quote['proration_credit_minor'] % 100)->toBe(0)
        ->and($quote['base_amount_minor'] % 100)->toBe(0)
        ->and($quote['provider_markup_amount_minor'] % 100)->toBe(0)
        ->and($quote['amount_after_minor'] % 100)->toBe(0)
        ->and($quote['amount_after_minor'])->toBe(
            $quote['amount_before_minor']
                - $quote['campaign_discount_minor']
                - $quote['discount_amount_minor']
                - $quote['proration_credit_minor'],
        );
})->with(['click', 'click_card']);

it('keeps the tiyin of the credit on a rail that can carry them', function (): void {
    [$user, $vip] = clickTiyinUpgrade();

    $checkout = app(CheckoutService::class);
    $exact = $checkout->quote($vip, $user, null, 'paynet');
    $whole = $checkout->quote($vip, $user, null, 'click');

    expect($exact['proration_credit_minor'] % 100)->not->toBe(0)
        ->and($whole['proration_credit_minor'])->toBe(intdiv($exact['proration_credit_minor'], 100) * 100)
        ->and($whole['amount_after_minor'])->toBe($exact['amount_after_minor'] + ($exact['proration_credit_minor'] % 100));
});

/**
 * The boundary production failed on, driven as Click drives it: the callback carries the amount
 * in whole soum, the binding check compares the exact minor figure, and a mismatch answers
 * `-5 User does not exist` — which the buyer reads as "the payment did not go through".
 */
it('accepts the click prepare of an upgrade the credit left fractional', function (): void {
    [$user, $vip] = clickTiyinUpgrade();

    $intent = app(CheckoutService::class)->createIntent($user, 'vip', 'click', null)['intent'];

    $payload = [
        'click_trans_id' => 70041,
        'service_id' => 'service-1',
        'click_paydoc_id' => 70042,
        'merchant_trans_id' => (string) data_get($intent->metadata, 'merchant_reference', $intent->public_id),
        'merchant_prepare_id' => 0,
        'amount' => (string) (int) round(((int) $intent->amount_minor) / 100),
        'action' => 0,
        'error' => 0,
        'sign_time' => now()->format('Y-m-d H:i:s'),
    ];
    $payload['sign_string'] = signClickWebhook($payload, 'click-secret');

    postJson('/payments/click/webhook', $payload)
        ->assertOk()
        ->assertJsonPath('error', 0);

    expect(PaymentEvent::query()->where('event', PaymentEvent::WEBHOOK_REFUSED_CLICK)->count())->toBe(0);
});
