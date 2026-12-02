<?php

use App\Enums\SeatStatus;
use App\Enums\SubscriptionStatus;
use App\Models\OrganizationMember;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentMethod;
use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\BillingInvariantMonitor;
use App\Services\Organizations\SeatService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Tests\Feature\Organizations\OrganizationTestSupport;

uses(RefreshDatabase::class);

function invariantPayment(int $amountMinor = 100_000): Payment
{
    $user = User::factory()->create();
    $provider = PaymentProvider::query()->create([
        'code' => 'invariant-test',
        'name' => 'Invariant Test',
        'is_active' => true,
    ]);

    return Payment::query()->create([
        'public_id' => 'invariant-payment-'.str()->random(12),
        'user_id' => $user->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $amountMinor,
        'currency' => 'UZS',
        'status' => 'refunded',
    ]);
}

/**
 * A refunded payment whose subscription still grants access, with the intent metadata
 * that decides whether that is a violation or the published behaviour.
 *
 * @param  array<string, mixed>|null  $intentMetadata  null creates no intent at all
 */
function invariantRefundedPaymentOnActiveSubscription(?array $intentMetadata): Payment
{
    $user = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->create([
        'code' => 'invariant-'.str()->random(8),
        'name' => 'Invariant Test',
        'is_active' => true,
    ]);

    $subscription = Subscription::query()->create([
        'user_id' => $user->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
    ]);

    $payment = Payment::query()->create([
        'public_id' => 'invariant-payment-'.str()->random(12),
        'user_id' => $user->getKey(),
        'provider_id' => $provider->getKey(),
        'plan_id' => $plan->getKey(),
        'subscription_id' => $subscription->getKey(),
        'amount_minor' => 100_000,
        'currency' => 'UZS',
        'status' => 'refunded',
    ]);

    if ($intentMetadata !== null) {
        $intent = PaymentIntent::query()->create([
            'public_id' => (string) Str::ulid(),
            'user_id' => $user->getKey(),
            'plan_id' => $plan->getKey(),
            'provider_id' => $provider->getKey(),
            'amount_minor' => 100_000,
            'currency' => 'UZS',
            'status' => 'paid',
            'metadata' => $intentMetadata,
        ]);

        $payment->forceFill(['payment_intent_id' => $intent->getKey()])->save();
    }

    return $payment->fresh(['intent', 'subscription']);
}

it('reports a healthy billing state without violations', function (): void {
    expect(app(BillingInvariantMonitor::class)->violations())->toBe([]);
});

it('emits a structured successful-run heartbeat for scheduler monitoring', function (): void {
    Log::spy();

    $this->artisan('billing:check-invariants')->assertExitCode(0);

    Log::shouldHaveReceived('info')
        ->once()
        ->with('billing.invariant.check_completed', \Mockery::on(fn (array $context): bool => $context['status'] === 'healthy'
            && $context['violation_type_count'] === 0
            && is_int($context['duration_ms'])
            && filled($context['checked_at'])));
});

it('detects over-refunds and manual-review backlog', function (): void {
    $payment = invariantPayment();

    PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $payment->provider_id,
        'type' => 'refund',
        'status' => 'refunded',
        'amount_minor' => 110_000,
    ]);
    PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $payment->provider_id,
        'type' => 'refund',
        'status' => 'pending_manual_review',
        'amount_minor' => 100_000,
    ]);

    $snapshot = app(BillingInvariantMonitor::class)->snapshot();

    expect($snapshot['over_refunded_payments'])->toBe(1)
        ->and($snapshot['manual_review_refunds'])->toBe(1);
});

it('returns a failing command exit code when a billing invariant is violated', function (): void {
    $payment = invariantPayment();
    $payment->forceFill(['status' => 'paid'])->save();
    PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $payment->provider_id,
        'type' => 'refund',
        'status' => 'refunded',
        'amount_minor' => 100_000,
    ]);

    $this->artisan('billing:check-invariants')->assertExitCode(1);
});

/**
 * A refunded automatic renewal deliberately leaves the subscription running
 * (`RefundRules::refundEndsSubscription()`), so counting it as a violation makes the
 * monitor alarm on healthy data and stay alarmed. A buyer-initiated refund on a still
 * access-granting subscription is the real invariant and must keep firing.
 */
it('does not treat a refunded automatic renewal as a still-active violation', function (): void {
    $this->seed(PlansSeeder::class);

    $renewal = invariantRefundedPaymentOnActiveSubscription(['renewal_origin' => true]);
    $initiated = invariantRefundedPaymentOnActiveSubscription(['change_type' => 'new']);
    $noIntent = invariantRefundedPaymentOnActiveSubscription(null);

    expect($renewal->intent->metadata['renewal_origin'])->toBeTrue()
        ->and($initiated->subscription->grantsAccess())->toBeTrue()
        ->and($noIntent->intent)->toBeNull();

    // Two of the three count: the buyer-initiated refund, and the one whose intent is
    // missing — absence is not proof of a renewal.
    expect(app(BillingInvariantMonitor::class)->snapshot()['refunded_subscription_still_active'])->toBe(2);
});

/**
 * CR-07: the per-licence `COUNT` became one grouped count. Drift is still drift — a
 * licence whose `seats_used` disagrees with the members actually holding a seat.
 */
it('counts a licence whose seats_used disagrees with its seated members', function (): void {
    $this->seed(PlansSeeder::class);

    $drifting = OrganizationTestSupport::organization();
    $driftingLicence = OrganizationTestSupport::licence($drifting, 5);
    app(SeatService::class)->activate(OrganizationTestSupport::member($drifting));
    app(SeatService::class)->activate(OrganizationTestSupport::member($drifting));
    $driftingLicence->forceFill(['seats_used' => 3])->save();

    $healthy = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($healthy, 5);
    app(SeatService::class)->activate(OrganizationTestSupport::member($healthy));

    expect(app(BillingInvariantMonitor::class)->snapshot()['organization_seats_used_drift'])->toBe(1);
});

/**
 * CR-07's other half: an organization with no seat-consuming member at all is absent from
 * the grouped result, and absent is not zero. Reading it as anything but zero drops the
 * licence out of the comparison, so an oversold `seats_used` on an empty school stops
 * being drift at all.
 */
it('counts a licence with no seated member at all rather than dropping it', function (): void {
    $this->seed(PlansSeeder::class);

    $empty = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($empty, 5)->forceFill(['seats_used' => 1])->save();

    $healthy = OrganizationTestSupport::organization();
    OrganizationTestSupport::licence($healthy, 5);
    app(SeatService::class)->activate(OrganizationTestSupport::member($healthy));

    expect(OrganizationMember::query()
        ->where('organization_id', $empty->getKey())
        ->whereIn('seat_status', SeatStatus::seatConsumingValues())
        ->count())->toBe(0)
        ->and(app(BillingInvariantMonitor::class)->snapshot()['organization_seats_used_drift'])->toBe(1);
});

/*
 * DB-06: nothing counted the rows guaranteed to refuse tonight, which is how an admin plan change
 * could leave `auto_renew` standing over a cleared amount unnoticed.
 */
it('counts a locally renewing subscription that has no amount or no card', function (): void {
    $this->seed(PlansSeeder::class);
    $planId = Plan::query()->where('code', 'plus')->value('id');

    $sound = Subscription::query()->create([
        'user_id' => User::factory()->create()->getKey(),
        'plan_id' => $planId,
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'current_period_starts_at' => now()->subMonth(),
        'current_period_ends_at' => now()->addMonth(),
        'auto_renew' => true,
        'payment_method_id' => PaymentMethod::query()->create([
            'user_id' => User::factory()->create()->getKey(),
            'provider' => 'click_card',
            'card_token' => 'TOK-SOUND',
            'card_number_masked' => '**** 1111',
            'status' => PaymentMethod::STATUS_ACTIVE,
            'verified_at' => now(),
        ])->getKey(),
        'renewal_amount_minor' => 6_900_000,
    ]);

    expect(app(BillingInvariantMonitor::class)->snapshot()['locally_renewing_subscriptions_that_cannot_charge'])->toBe(0);

    // The state an admin plan change leaves: the flag and the card stand, the amount is gone.
    $sound->forceFill(['renewal_amount_minor' => null])->save();

    expect(app(BillingInvariantMonitor::class)->snapshot()['locally_renewing_subscriptions_that_cannot_charge'])->toBe(1);

    // And the other half of the invariant: the amount stands, the card is gone.
    $sound->forceFill(['renewal_amount_minor' => 6_900_000, 'payment_method_id' => null])->save();

    expect(app(BillingInvariantMonitor::class)->snapshot()['locally_renewing_subscriptions_that_cannot_charge'])->toBe(1);
});
