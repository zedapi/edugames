<?php

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\RefundRules;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
    LemonSqueezyTestSupport::configure();
});

/**
 * A payment plus the intent whose metadata decides which allowance it spends. The renewal
 * marker is what `createProviderOriginIntent()` writes, so the branch is on payment type
 * and never on provider code.
 */
function allowancePayment(
    User $user,
    bool $renewal,
    string $status = PaymentStatus::Paid->value,
    ?DateTimeInterface $refundedAt = null,
): Payment {
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = LemonSqueezyTestSupport::configure();

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => (int) $plan->price_minor,
        'currency' => 'UZS',
        'status' => 'paid',
        'metadata' => $renewal ? ['renewal_origin' => true] : ['change_type' => 'new'],
    ]);

    return Payment::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'payment_intent_id' => $intent->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => (int) $plan->price_minor,
        'currency' => 'UZS',
        'status' => $status,
        'refunded_at' => $refundedAt,
    ]);
}

it('spends the lifetime allowance on a buyer-initiated payment only once', function (): void {
    $user = User::factory()->create();
    $candidate = allowancePayment($user, renewal: false);

    expect(RefundRules::allowanceIsSpent($candidate))->toBeFalse();

    allowancePayment($user, renewal: false, status: PaymentStatus::Refunded->value, refundedAt: now()->subMonth());

    expect(RefundRules::allowanceIsSpent($candidate->fresh()))->toBeTrue();
});

/**
 * An automatic charge is not one the buyer initiated, so a spent lifetime allowance may
 * not refuse it and refunding it may not spend one.
 */
it('exempts an automatic renewal from the lifetime allowance in both directions', function (): void {
    $user = User::factory()->create();
    allowancePayment($user, renewal: false, status: PaymentStatus::Refunded->value, refundedAt: now()->subMonth());

    $renewal = allowancePayment($user, renewal: true);

    expect(RefundRules::allowanceIsSpent($renewal))->toBeFalse();

    $buyerInitiated = allowancePayment($user, renewal: false);
    allowancePayment($user, renewal: true, status: PaymentStatus::Refunded->value, refundedAt: now()->subWeek());

    // The refunded renewal must not be read as the account's one lifetime refund.
    expect(RefundRules::allowanceIsSpent($buyerInitiated))->toBeTrue()
        ->and(RefundRules::RENEWAL_REFUNDS_PER_YEAR)->toBe(2);
});

it('caps automatic renewal refunds at two per rolling twelve months', function (): void {
    $user = User::factory()->create();
    $candidate = allowancePayment($user, renewal: true);

    allowancePayment($user, renewal: true, status: PaymentStatus::Refunded->value, refundedAt: now()->subMonths(2));

    expect(RefundRules::allowanceIsSpent($candidate->fresh()))->toBeFalse();

    allowancePayment($user, renewal: true, status: PaymentStatus::Refunded->value, refundedAt: now()->subMonths(6));

    // The third inside the window is the one the owner's cap refuses.
    expect(RefundRules::allowanceIsSpent($candidate->fresh()))->toBeTrue();
});

it('does not count a renewal refund that fell outside the rolling window', function (): void {
    $user = User::factory()->create();
    $candidate = allowancePayment($user, renewal: true);

    allowancePayment($user, renewal: true, status: PaymentStatus::Refunded->value, refundedAt: now()->subMonths(2));
    allowancePayment($user, renewal: true, status: PaymentStatus::Refunded->value, refundedAt: now()->subYear()->subDay());

    expect(RefundRules::allowanceIsSpent($candidate->fresh()))->toBeFalse();
});

/**
 * An absent value must fail closed: a refunded row with no `refunded_at` cannot be placed
 * outside the window, so it counts inside it.
 */
it('counts a refunded renewal with no refund date inside the window', function (): void {
    $user = User::factory()->create();
    $candidate = allowancePayment($user, renewal: true);

    allowancePayment($user, renewal: true, status: PaymentStatus::Refunded->value, refundedAt: now()->subMonths(2));
    allowancePayment($user, renewal: true, status: PaymentStatus::Refunded->value, refundedAt: null);

    expect(RefundRules::allowanceIsSpent($candidate->fresh()))->toBeTrue();
});
