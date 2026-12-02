<?php

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentTransaction;
use App\Services\Billing\BillingInvariantMonitor;
use App\Services\Billing\CheckoutService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

it('keeps an intent paid mid-pass and its payment paid while still expiring the genuinely stale sibling', function (): void {
    [, , , $racing] = idempotencyBoundIntent('paynet', [], 'race-paid-intent');
    $racing->forceFill(['expires_at' => now()->subHour()])->save();

    [, , , $stale] = idempotencyBoundIntent('click', [], 'race-stale-intent');
    $stale->forceFill(['expires_at' => now()->subHour()])->save();

    $flipped = false;
    PaymentIntent::retrieved(function (PaymentIntent $retrieved) use ($racing, &$flipped): void {
        if ($flipped || $retrieved->getKey() !== $racing->getKey()) {
            return;
        }

        $flipped = true;
        DB::table('payment_intents')
            ->where('id', $racing->getKey())
            ->update(['status' => 'paid', 'confirmed_at' => now()]);
        DB::table('payments')
            ->where('payment_intent_id', $racing->getKey())
            ->update(['status' => PaymentStatus::Paid->value]);
    });

    $expired = app(CheckoutService::class)->expirePendingIntents();

    expect($flipped)->toBeTrue()
        ->and($expired)->toBe(1)
        ->and(PaymentIntent::query()->whereKey($racing->getKey())->value('status'))->toBe('paid')
        ->and(Payment::query()->where('payment_intent_id', $racing->getKey())->sole()->status)->toBe(PaymentStatus::Paid)
        ->and(PaymentIntent::query()->whereKey($stale->getKey())->value('status'))->toBe('expired')
        ->and(Payment::query()->where('payment_intent_id', $stale->getKey())->sole()->status)->toBe(PaymentStatus::Expired);
});

it('flags a paid charge transaction on a non-paid payment but tolerates a refunded payment', function (): void {
    [, , $provider, , $diverged] = idempotencyBoundIntent('paynet', [], 'divergence-intent');
    $diverged->forceFill(['status' => PaymentStatus::Expired->value])->save();
    PaymentTransaction::query()->create([
        'payment_id' => $diverged->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => 'charge-diverged',
        'type' => 'charge',
        'status' => 'paid',
        'amount_minor' => $diverged->amount_minor,
    ]);

    [, , $refundedProvider, , $refunded] = idempotencyBoundIntent('click', [], 'refunded-intent');
    $refunded->forceFill(['status' => PaymentStatus::Paid->value])->save();
    $refunded->forceFill(['status' => PaymentStatus::Refunded->value])->save();
    PaymentTransaction::query()->create([
        'payment_id' => $refunded->getKey(),
        'provider_id' => $refundedProvider->getKey(),
        'external_id' => 'charge-refunded',
        'type' => 'charge',
        'status' => 'paid',
        'amount_minor' => $refunded->amount_minor,
    ]);

    expect(app(BillingInvariantMonitor::class)->snapshot()['charge_payment_status_divergence'])->toBe(1);
});
