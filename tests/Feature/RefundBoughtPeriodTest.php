<?php

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use Illuminate\Validation\ValidationException;
use Illuminate\Support\Str;
use App\Services\Billing\SupportRefundRequestService;
use App\Services\Billing\Refunds\RefundEligibility;
use App\Services\Billing\RefundRules;
use App\Models\RefundRequest;
use App\Models\PaymentMethod;
use App\Models\PaymentEvent;
use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\BillingInvariantMonitor;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\RefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\Feature\Billing\SubscriptionQueueTestSupport;

uses(RefreshDatabase::class, SubscriptionQueueTestSupport::class);

beforeEach(function (): void {
    Http::preventStrayRequests();
    $this->bootQueueScenario();
    config(['edugames.payments.click.merchant_id' => 'merchant-1']);
    PaymentProvider::query()->updateOrCreate(['code' => 'click'], ['name' => 'Click', 'is_active' => true]);
});

function boughtPayment(User $user, string $planCode): Payment
{
    $checkout = app(CheckoutService::class);
    $intent = $checkout->createIntent($user, $planCode, 'click', null)['intent'];
    app(CheckoutService::class)->confirmPaid($intent, 'charge-'.$intent->public_id, []);

    return Payment::query()->where('payment_intent_id', $intent->getKey())->firstOrFail();
}

function refundInFull(Payment $payment): void
{
    $provider = PaymentProvider::query()->firstOrCreate(['code' => 'manual_test'], ['name' => 'Manual Test', 'is_active' => true]);
    $payment->forceFill(['provider_id' => $provider->getKey()])->save();
    PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => (string) $payment->external_transaction_id,
        'type' => 'charge',
        'status' => 'paid',
        'amount_minor' => $payment->amount_minor,
        'payload' => [],
    ]);

    app(RefundService::class)->refund($payment->fresh(), 'Requested by the buyer.');
    expect($payment->fresh()->status)->toBe(PaymentStatus::Refunded);
}

function refundAtProvider(Payment $payment): void
{
    app(RefundService::class)->recordProviderInitiatedRefund($payment, (int) $payment->amount_minor, 'provider-refund-'.$payment->getKey(), 'Refunded at the provider.', 'provider-key-'.$payment->getKey());
    expect($payment->fresh()->status)->toBe(PaymentStatus::Refunded);
}

function upgradedBuyer(): array
{
    $user = User::factory()->create();
    $plus = boughtPayment($user, 'plus');
    test()->travelTo(now()->addDays(2));
    $premium = boughtPayment($user, 'premium');

    return [$user, $plus->fresh(), $premium->fresh()];
}

function rowOf(Payment $payment): Subscription
{
    return Subscription::query()->with('plan')->findOrFail($payment->fresh()->subscription_id);
}

function periodUnresolvedEvents(): int
{
    return PaymentEvent::query()
        ->where('event', PaymentEvent::REFUND_PERIOD_UNRESOLVED)
        ->where('severity', PaymentEvent::SEVERITY_ERROR)
        ->count();
}

it('stores on each payment the time that payment bought', function (): void {
    $user = User::factory()->create();
    $first = boughtPayment($user, 'plus');
    $second = boughtPayment($user, 'plus');

    expect($first->fresh()->period_starts_at->equalTo($this->now))->toBeTrue()
        ->and($first->fresh()->period_ends_at->equalTo($this->now->copy()->addMonths(1)))->toBeTrue()
        ->and($second->period_starts_at->equalTo($first->fresh()->period_ends_at))->toBeTrue()
        ->and($second->period_ends_at->equalTo($this->now->copy()->addMonths(2)))->toBeTrue();
});

it('removes exactly the unused time of the refunded first payment and moves what follows', function (): void {
    $user = User::factory()->create();
    $first = boughtPayment($user, 'plus');
    $second = boughtPayment($user, 'plus');
    $queued = $this->grantPlan($user, 'plus');
    rowOf($first)->forceFill(['auto_renew' => true, 'renewal_amount_minor' => 100])->save();

    $this->travelTo($this->now->copy()->addDays(5));
    $unused = $first->fresh()->period_ends_at->getTimestamp() - now()->getTimestamp();
    $expectedEnd = rowOf($second)->current_period_ends_at->copy()->subSeconds($unused);
    $expectedStart = $second->fresh()->period_starts_at->copy()->subSeconds($unused);

    refundInFull($first);
    $row = rowOf($second);

    expect($row->statusValue())->toBe(SubscriptionStatus::Active->value)
        ->and($row->current_period_ends_at->equalTo($expectedEnd))->toBeTrue()
        ->and($row->ends_at->equalTo($expectedEnd))->toBeTrue()
        ->and($second->fresh()->period_starts_at->equalTo($expectedStart))->toBeTrue()
        ->and($second->fresh()->period_ends_at->equalTo($expectedEnd))->toBeTrue()
        ->and($queued->fresh()->current_period_starts_at->equalTo($expectedEnd))->toBeTrue()
        ->and($row->auto_renew)->toBeFalse()
        ->and($row->renewal_amount_minor)->toBeNull()
        ->and(periodUnresolvedEvents())->toBe(0)
        ->and(app(BillingInvariantMonitor::class)->snapshot()['refunded_subscription_still_active'])->toBe(0);
});

it('removes only the second payment and leaves the first period intact', function (): void {
    $user = User::factory()->create();
    $first = boughtPayment($user, 'plus');
    $second = boughtPayment($user, 'plus');

    refundInFull($second);

    expect(rowOf($first)->current_period_ends_at->equalTo($this->now->copy()->addMonths(1)))->toBeTrue()
        ->and($first->fresh()->period_ends_at->equalTo($this->now->copy()->addMonths(1)))->toBeTrue()
        ->and(rowOf($first)->statusValue())->toBe(SubscriptionStatus::Active->value);
});

it('still ends access when the only payment is refunded', function (): void {
    $user = User::factory()->create();
    $only = boughtPayment($user, 'plus');

    $this->travelTo($this->now->copy()->addDays(3));
    refundInFull($only);

    expect(rowOf($only)->statusValue())->toBe(SubscriptionStatus::Refunded->value)
        ->and($this->activePlanCode($user))->not->toBe('plus');
});

it('keeps the end and records one event when the refunded payment has no stored period', function (): void {
    $user = User::factory()->create();
    $first = boughtPayment($user, 'plus');
    $second = boughtPayment($user, 'plus');
    Payment::query()->whereKey($second->getKey())->update(['period_starts_at' => null, 'period_ends_at' => null]);
    $end = rowOf($second)->current_period_ends_at;

    refundInFull($second->fresh());

    expect(rowOf($first)->current_period_ends_at->equalTo($end))->toBeTrue()
        ->and(rowOf($first)->statusValue())->toBe(SubscriptionStatus::Active->value)
        ->and(periodUnresolvedEvents())->toBe(1);
});

it('falls back to the plan the remaining payment bought', function (): void {
    $user = User::factory()->create();
    $premium = boughtPayment($user, 'premium');
    $plus = boughtPayment($user, 'plus');
    expect(rowOf($plus)->plan->code)->toBe('plus');

    refundInFull($plus);

    expect(rowOf($premium)->plan->code)->toBe('premium')
        ->and(rowOf($premium)->current_period_ends_at->equalTo($this->now->copy()->addMonths(3)))->toBeTrue()
        ->and(periodUnresolvedEvents())->toBe(0);
});

it('keeps the plan and records an event when no other stored period can name one', function (): void {
    $user = User::factory()->create();
    $legacy = boughtPayment($user, 'premium');
    $plus = boughtPayment($user, 'plus');
    Payment::query()->whereKey($legacy->getKey())->update(['period_starts_at' => null, 'period_ends_at' => null]);
    $intent = $plus->intent;
    $intent->forceFill(['metadata' => array_diff_key((array) $intent->metadata, ['previous_plan_id' => null])])->save();

    refundInFull($plus->fresh());

    expect(rowOf($legacy)->plan->code)->toBe('plus')
        ->and(periodUnresolvedEvents())->toBe(1);
});

it('leaves a later higher plan alone when the replaced plan is refunded', function (): void {
    $user = User::factory()->create();
    $plus = boughtPayment($user, 'plus');
    $this->travelTo($this->now->copy()->addDays(10));
    $premium = boughtPayment($user, 'premium');
    $end = rowOf($premium)->current_period_ends_at;

    expect($plus->fresh()->period_ends_at->equalTo(now()))->toBeTrue();

    refundAtProvider($plus->fresh());

    expect(rowOf($premium)->plan->code)->toBe('premium')
        ->and(rowOf($premium)->current_period_ends_at->equalTo($end))->toBeTrue()
        ->and(rowOf($premium)->statusValue())->toBe(SubscriptionStatus::Active->value)
        ->and(PaymentEvent::query()->where('event', PaymentEvent::REFUND_PERIOD_UNRESOLVED)->sole()->context['reason'])->toBe('spent_as_upgrade_credit');
});

it('still ends a provider-managed row when another charge is recorded on it', function (): void {
    $user = User::factory()->create();
    $first = boughtPayment($user, 'plus');
    $second = boughtPayment($user, 'plus');
    rowOf($first)->forceFill(['provider_subscription_id' => 'provider-sub-1'])->save();
    Payment::query()->whereKey([$first->getKey(), $second->getKey()])->update(['period_starts_at' => null, 'period_ends_at' => null]);

    refundInFull($first->fresh());

    expect(rowOf($second)->statusValue())->toBe(SubscriptionStatus::Refunded->value)
        ->and(periodUnresolvedEvents())->toBe(0);
});

it('refuses to refund on its own a payment carried into a paid upgrade', function (bool $storedBasis): void {
    [$user, $plus, $premium] = upgradedBuyer();

    if (! $storedBasis) {
        $metadata = $premium->intent->metadata;
        unset($metadata['proration_basis_payment_id']);
        $premium->intent->forceFill(['metadata' => $metadata])->save();
    }

    $eligibility = app(SupportRefundRequestService::class)->eligibility($user, $plus);

    $this->actingAs($user)->get('/en/payments')->assertOk()->assertSee('data-refund-refused', false);
    $this->actingAs($this->admin);

    expect($eligibility->code)->toBe(RefundEligibility::CODE_CARRIED_INTO_UPGRADE)
        ->and(fn () => app(SupportRefundRequestService::class)->submit($user, $plus->public_id, 'Please return the first payment.'))
        ->toThrow(ValidationException::class, __('billing.refund_request.errors.carried_into_upgrade'))
        ->and(fn () => refundInFull($plus))
        ->toThrow(ValidationException::class, __('admin.payments.errors.refund_carried_into_upgrade'))
        ->and($plus->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and(RefundRequest::query()->count())->toBe(0);
})->with(['stored basis' => true, 'order from before the basis was stored' => false]);

it('publishes the carried-payment refusal in the refund policy of every locale', function (string $locale, string $clause): void {
    $this->get("/{$locale}/refund")->assertOk()->assertSee($clause);
})->with([
    'uz' => ['uz', "yuqoriroq tarif to'lovi amalda turgan paytda avvalgi to'lov alohida qaytarilmaydi"],
    'ru' => ['ru', 'этот платёж нельзя вернуть отдельно, пока действует платёж за более высокий тариф'],
    'en' => ['en', 'that payment cannot be refunded on its own while the payment for the higher plan stands'],
    'de' => ['de', 'kann diese Zahlung nicht einzeln erstattet werden, solange die Zahlung für den höheren Tarif besteht'],
    'es' => ['es', 'ese pago no puede reembolsarse por separado mientras siga vigente el pago del plan superior'],
]);

it('refuses to approve a request once the payment was carried into an upgrade', function (): void {
    $user = User::factory()->create();
    $plus = boughtPayment($user, 'plus')->fresh();
    $request = RefundRequest::query()->create(['public_id' => (string) Str::ulid(), 'payment_id' => $plus->getKey(), 'user_id' => $user->getKey(), 'status' => RefundRequest::STATUS_PENDING, 'reason' => 'Asked first.']);
    $premium = boughtPayment($user, 'plus');
    $premium->intent->forceFill(['metadata' => array_merge($premium->intent->metadata, ['proration_credit_minor' => 100, 'proration_basis_payment_id' => $plus->getKey()])])->save();

    expect(fn () => app(SupportRefundRequestService::class)->approve($this->admin, $request, 'Approved.'))
        ->toThrow(ValidationException::class, __('billing.refund_request.errors.carried_into_upgrade'))
        ->and($request->fresh()->status)->toBe(RefundRequest::STATUS_PENDING);
});

it('refuses the carried payment once the upgrade refund has spent the account allowance', function (): void {
    [$user, $plus, $premium] = upgradedBuyer();
    $premium->forceFill(['status' => PaymentStatus::Refunded, 'refunded_at' => now()])->save();

    $eligibility = app(SupportRefundRequestService::class)->eligibility($user, $plus);

    expect($eligibility->allowed)->toBeFalse()
        ->and($eligibility->code)->not->toBe(RefundEligibility::CODE_CARRIED_INTO_UPGRADE)
        ->and(RefundRules::allowanceIsSpent($plus))->toBeTrue();
});

it('stops card renewal when a refunded payment has no stored period', function (): void {
    $user = User::factory()->create();
    $first = boughtPayment($user, 'plus');
    $second = boughtPayment($user, 'plus');
    Payment::query()->whereKey($second->getKey())->update(['period_starts_at' => null, 'period_ends_at' => null]);
    $card = PaymentMethod::query()->create(['user_id' => $user->getKey(), 'provider' => 'click_card', 'card_token' => 'TOK-RENEW', 'card_number_masked' => '**** 1234', 'card_type' => 'uzcard', 'status' => PaymentMethod::STATUS_ACTIVE, 'verified_at' => now()]);
    rowOf($first)->forceFill(['auto_renew' => true, 'payment_method_id' => $card->getKey(), 'renewal_amount_minor' => 100])->save();
    $end = rowOf($first)->current_period_ends_at;

    refundInFull($second->fresh());
    $row = rowOf($first);

    expect($row->current_period_ends_at->equalTo($end))->toBeTrue()
        ->and($row->auto_renew)->toBeFalse()
        ->and($row->payment_method_id)->toBeNull()
        ->and($row->renewal_amount_minor)->toBeNull();
});

it('stacks a full-price terminal purchase of a higher plan instead of treating it as credited', function (): void {
    $user = User::factory()->create();
    $plus = boughtPayment($user, 'plus')->fresh();
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();

    $intent = app(CheckoutService::class)->createProviderOriginIntent($user->fresh(), $premium, 'click', (int) $premium->price_minor, currency: 'UZS');

    expect(data_get($intent->metadata, 'change_type'))->toBe('upgrade_uncredited')
        ->and((int) data_get($intent->metadata, 'proration_credit_minor'))->toBe(0)
        ->and(data_get($intent->metadata, 'proration_basis_payment_id'))->toBeNull();

    app(CheckoutService::class)->confirmPaid($intent, 'terminal-1', []);

    expect(rowOf($plus)->plan->code)->toBe('premium')
        ->and(rowOf($plus)->current_period_ends_at->equalTo($plus->period_ends_at->copy()->addMonths(3)))->toBeTrue();
});

it('leaves a first terminal purchase as a new one', function (): void {
    $user = User::factory()->create();
    $premium = Plan::query()->where('code', 'premium')->firstOrFail();

    $intent = app(CheckoutService::class)->createProviderOriginIntent($user, $premium, 'click', (int) $premium->price_minor, currency: 'UZS');
    app(CheckoutService::class)->confirmPaid($intent, 'terminal-2', []);
    $payment = Payment::query()->where('payment_intent_id', $intent->getKey())->firstOrFail();

    expect(data_get($intent->metadata, 'change_type'))->toBe('new')
        ->and(rowOf($payment)->current_period_ends_at->equalTo($this->now->copy()->addMonths(3)))->toBeTrue();
});

it('names the spent allowance before the upgrade that carried the payment', function (): void {
    [$user, $plus] = upgradedBuyer();
    Tests\Feature\Billing\RefundRequestTestSupport::scenario(user: $user, status: PaymentStatus::Refunded->value, paidAt: now()->subMonth());

    expect(app(SupportRefundRequestService::class)->eligibility($user, $plus)->code)->toBe(RefundEligibility::CODE_ALLOWANCE_SPENT);
});
