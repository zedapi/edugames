<?php

use App\Models\Payment;
use App\Models\User;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::fakeCheckoutApi();
});

/**
 * The row carries no effective dating, so the intent's snapshot is the only price history
 * there is: a later edit may not reach a captured intent, payment or receipt.
 */
it('leaves a captured intent and payment untouched when the price row is edited afterwards', function (): void {
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::orderCreated($intent))->assertOk();

    $payment = Payment::query()->where('payment_intent_id', $intent->getKey())->firstOrFail();
    $before = [
        'intent_amount' => (int) $intent->fresh()->amount_minor,
        'intent_currency' => (string) $intent->fresh()->currency,
        'payment_amount' => (int) $payment->amount_minor,
        'payment_currency' => (string) $payment->currency,
        'metadata' => $intent->fresh()->metadata,
    ];

    LemonSqueezyTestSupport::moveToUsdStore('premium', 1199);

    $afterIntent = $intent->fresh();
    $afterPayment = $payment->fresh();

    expect((int) $afterIntent->amount_minor)->toBe($before['intent_amount'])
        ->and((string) $afterIntent->currency)->toBe($before['intent_currency'])
        ->and($afterIntent->metadata)->toBe($before['metadata'])
        ->and((int) $afterPayment->amount_minor)->toBe($before['payment_amount'])
        ->and((string) $afterPayment->currency)->toBe($before['payment_currency']);
});
