<?php

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Events\UserNotificationsUpdated;
use App\Models\AdminAuditLog;
use App\Models\NotificationRecipient;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\RefundRequest;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\Billing\AdminSubscriptionManagementService;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Billing\Refunds\RefundGatewayResult;
use App\Services\Billing\RefundService;
use App\Services\Billing\WithdrawalManagementService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Billing\LemonSqueezyTestSupport;
use Tests\Feature\Billing\RowLockQueryLog;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    config([
        'edugames.payments.click.refund_contract_certified' => true,
        'edugames.payments.paynet.refund_contract_certified' => true,
    ]);
});

function refundablePaymentFixture(string $providerCode = 'manual_test'): array
{
    $admin = User::factory()->admin()->create();
    $customer = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->create([
        'code' => $providerCode,
        'name' => 'Manual Test',
        'is_active' => true,
    ]);
    $subscription = Subscription::query()->create([
        'user_id' => $customer->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now()->subDay(),
        'ends_at' => now()->addMonth(),
        'current_period_starts_at' => now()->subDay(),
        'current_period_ends_at' => now()->addMonth(),
    ]);
    $payment = Payment::query()->create([
        'public_id' => 'refund-payment-001',
        'user_id' => $customer->getKey(),
        'plan_id' => $plan->getKey(),
        'subscription_id' => $subscription->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => 100000,
        'currency' => 'UZS',
        'status' => 'paid',
        'external_transaction_id' => 'charge-001',
    ]);
    PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => 'charge-001',
        'type' => 'charge',
        'status' => 'paid',
        'amount_minor' => 100000,
        'payload' => ['seeded' => true],
    ]);

    return compact('admin', 'customer', 'plan', 'provider', 'payment', 'subscription');
}

it('records a successful full refund as a standalone refund transaction and marks the subscription refunded', function (): void {
    ['admin' => $admin, 'payment' => $payment, 'subscription' => $subscription] = refundablePaymentFixture();

    $this->actingAs($admin);

    $refund = app(RefundService::class)->refund($payment, 'Parent requested a full reversal.');

    expect($refund->type)->toBe('refund')
        ->and($refund->status)->toBe('refunded')
        ->and($refund->amount_minor)->toBe(100000)
        ->and($refund->idempotency_key)->not->toBeNull()
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and($payment->fresh()->refunded_at)->not->toBeNull()
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Refunded)
        ->and(AdminAuditLog::query()->where('action', 'payment.refunded')->count())->toBe(1);
});

it('rejects partial refunds because only full refunds are supported', function (): void {
    ['admin' => $admin, 'payment' => $payment, 'subscription' => $subscription] = refundablePaymentFixture();

    $this->actingAs($admin);

    expect(fn () => app(RefundService::class)->refund($payment, 'Pro-rated refund after support escalation.', '250.00'))
        ->toThrow(ValidationException::class)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Active);
});

it('returns the same refund for a repeated idempotency key and blocks a second distinct refund once the payment is exhausted', function (): void {
    ['admin' => $admin, 'payment' => $payment] = refundablePaymentFixture();

    $this->actingAs($admin);
    $service = app(RefundService::class);

    $first = $service->refund($payment, 'Duplicate-safe refund request.', null, 'refund-key-001');
    $second = $service->refund($payment->fresh(), 'Duplicate-safe refund request.', null, 'refund-key-001');

    expect($second->is($first))->toBeTrue()
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(1);

    expect(fn () => $service->refund($payment->fresh(), 'Second refund should be blocked.', '10.00', 'refund-key-002'))
        ->toThrow(ValidationException::class);
});

it('keeps an unconfigured provider refund pending for manual review without changing access', function (): void {
    ['admin' => $admin, 'payment' => $payment, 'subscription' => $subscription] = refundablePaymentFixture('click');
    config([
        'edugames.payments.click.refund_url' => '',
        'edugames.payments.click.service_id' => '',
        'edugames.payments.click.merchant_id' => '',
        'edugames.payments.click.secret_key' => '',
    ]);
    $this->actingAs($admin);

    $refund = app(RefundService::class)->refund($payment, 'Provider config needs review.');

    expect($refund->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and(data_get($refund->payload, 'gateway.review_reason'))->toBe('provider_config_missing')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Active)
        ->and(AdminAuditLog::query()->where('action', 'payment.refund_pending_manual_review')->count())->toBe(1);
});

it('processes a click refund from a confirmed mock response and retries pending manual review safely', function (): void {
    ['admin' => $admin, 'payment' => $payment, 'subscription' => $subscription] = refundablePaymentFixture('click');
    $this->actingAs($admin);
    config([
        'edugames.payments.click.refund_url' => '',
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.merchant_id' => 'merchant-1',
        'edugames.payments.click.secret_key' => 'test-secret',
    ]);

    $pending = app(RefundService::class)->refund($payment, 'Retry after provider setup.', null, 'click-refund-001');
    expect($pending->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW);

    config(['edugames.payments.click.refund_url' => 'https://click.example.test/refunds']);
    Http::fake([
        'https://click.example.test/refunds' => Http::response([
            'status' => 'refunded',
            'refund_id' => 'click-refund-external-001',
        ]),
    ]);

    $refund = app(RefundService::class)->retryPending($pending);

    expect($refund->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and($refund->external_id)->toBe('click-refund-external-001')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Refunded)
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(1);

    Http::assertSent(fn (Request $request): bool => $request->url() === 'https://click.example.test/refunds'
        && $request->hasHeader('Idempotency-Key', 'click-refund-001')
        && $request['amount_minor'] === 100000);
});

it('moves stale processing refunds to manual review without retrying an unknown economic outcome', function (): void {
    ['admin' => $admin, 'payment' => $payment, 'provider' => $provider] = refundablePaymentFixture('click');
    $this->actingAs($admin);
    Event::fake([UserNotificationsUpdated::class]);

    // Simulate a crash between the provider call and the local finalize: the refund
    // row stays in `processing` with no committed outcome.
    $stuck = PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => null,
        'type' => 'refund',
        'idempotency_key' => 'stale-refund-001',
        'status' => 'processing',
        'amount_minor' => 100000,
        'payload' => ['reason' => 'Crashed mid refund.'],
    ]);
    DB::table('payment_transactions')->where('id', $stuck->getKey())->update(['updated_at' => now()->subHour()]);

    expect(app(RefundService::class)->reconcileStaleProcessing(30))->toBe(1);

    $stuck->refresh();
    expect($stuck->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and(data_get($stuck->payload, 'stale_processing.detected_at'))->not->toBeNull()
        ->and(AdminAuditLog::query()->where('action', 'payment.refund_pending_manual_review')->count())->toBe(1)
        ->and(NotificationRecipient::query()->count())->toBeGreaterThan(0);

    Event::assertDispatched(
        UserNotificationsUpdated::class,
        fn (UserNotificationsUpdated $event): bool => $event->broadcastOn()->name === 'private-users.'.$admin->getKey().'.notifications',
    );

    config([
        'edugames.payments.click.refund_url' => 'https://click.example.test/refunds',
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.merchant_id' => 'merchant-1',
        'edugames.payments.click.secret_key' => 'test-secret',
    ]);
    Http::fake([
        'https://click.example.test/refunds' => Http::response([
            'status' => 'refunded',
            'refund_id' => 'click-refund-external-002',
        ]),
    ]);

    expect(fn () => app(RefundService::class)->retryPending($stuck))
        ->toThrow(ValidationException::class);

    expect($stuck->fresh()->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(1);

    Http::assertNothingSent();
});

it('does not disturb refunds that are still actively processing', function (): void {
    ['admin' => $admin, 'payment' => $payment, 'provider' => $provider] = refundablePaymentFixture('click');
    $this->actingAs($admin);

    $active = PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => null,
        'type' => 'refund',
        'idempotency_key' => 'active-refund-001',
        'status' => 'processing',
        'amount_minor' => 100000,
        'payload' => ['reason' => 'Still running.'],
    ]);

    expect(app(RefundService::class)->reconcileStaleProcessing(30))->toBe(0)
        ->and($active->fresh()->status)->toBe('processing');
});

it('updates only the subscription explicitly linked to the refunded payment', function (): void {
    ['admin' => $admin, 'customer' => $customer, 'plan' => $plan, 'payment' => $payment, 'subscription' => $linked] = refundablePaymentFixture();
    $decoy = Subscription::query()->create([
        'user_id' => $customer->getKey(),
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'payment',
        'starts_at' => now(),
        'ends_at' => now()->addMonths(2),
        'current_period_starts_at' => now(),
        'current_period_ends_at' => now()->addMonths(2),
    ]);
    $this->actingAs($admin);

    app(RefundService::class)->refund($payment, 'Refund the explicitly linked billing period.');

    expect($linked->fresh()->status)->toBe(SubscriptionStatus::Refunded)
        ->and($decoy->fresh()->status)->toBe(SubscriptionStatus::Active);
});

it('flags a committed withdrawal the net balance no longer covers after a refund', function (): void {
    config()->set('edugames.payments.settlement.fee_bps.manual_test', 100);
    ['admin' => $admin, 'payment' => $payment] = refundablePaymentFixture();

    Payment::query()->create([
        'public_id' => 'PAY-NET-REVIEW-0000000001',
        'user_id' => $payment->user_id,
        'provider_id' => $payment->provider_id,
        'amount_minor' => 1_000_000,
        'currency' => 'UZS',
        'status' => 'paid',
    ]);

    $withdrawal = Withdrawal::query()->create([
        'public_id' => '01JWDRNETREVIEW0000000001',
        'requested_by_id' => $admin->getKey(),
        'amount_minor' => 1_000_000,
        'currency' => 'UZS',
        'status' => Withdrawal::STATUS_PENDING,
        'destination_type' => Withdrawal::DESTINATION_BANK_CARD,
        'destination_label' => 'Corporate card',
    ]);

    $this->actingAs($admin);

    app(RefundService::class)->refund($payment, 'Refund that the gross balance would still cover.');

    expect(Payment::netCapturedBalanceMinor())->toBe(990_000 + 99_000 - 100_000)
        ->and($withdrawal->fresh()->requires_review)->toBeTrue();
});

it('flags committed withdrawals for review when a refund creates an over-withdrawn state', function (): void {
    ['admin' => $admin, 'payment' => $payment] = refundablePaymentFixture();

    $withdrawal = Withdrawal::query()->create([
        'public_id' => '01JWDRREFUNDREVIEW00000001',
        'requested_by_id' => $admin->getKey(),
        'amount_minor' => 50_000,
        'currency' => 'UZS',
        'status' => Withdrawal::STATUS_PENDING,
        'destination_type' => Withdrawal::DESTINATION_BANK_CARD,
        'destination_label' => 'Corporate card',
    ]);

    $this->actingAs($admin);

    app(RefundService::class)->refund($payment, 'Refund after a payout request was queued.');

    expect($withdrawal->fresh()->requires_review)->toBeTrue();
});

it('counts a settled partial refund when a refund re-flags committed withdrawals', function (): void {
    ['admin' => $admin, 'payment' => $payment, 'customer' => $customer, 'plan' => $plan, 'provider' => $provider] = refundablePaymentFixture();

    $partial = Payment::query()->create([
        'public_id' => 'refund-payment-002',
        'user_id' => $customer->getKey(),
        'plan_id' => $plan->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => 80_000,
        'currency' => 'UZS',
        'status' => 'paid',
        'external_transaction_id' => 'charge-002',
    ]);
    PaymentTransaction::query()->create([
        'payment_id' => $partial->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => 'partial-002',
        'type' => 'refund',
        'status' => RefundGatewayResult::REFUNDED,
        'amount_minor' => 30_000,
        'idempotency_key' => 'partial-refund-'.$partial->getKey(),
    ]);

    // Kept after the full refund below: 80 000 less the 30 000 already returned, one short of this.
    $withdrawal = Withdrawal::query()->create([
        'public_id' => '01JWDRREFUNDREVIEW00000002',
        'requested_by_id' => $admin->getKey(),
        'amount_minor' => 50_001,
        'currency' => 'UZS',
        'status' => Withdrawal::STATUS_PENDING,
        'destination_type' => Withdrawal::DESTINATION_BANK_CARD,
        'destination_label' => 'Corporate card',
    ]);

    $this->actingAs($admin);

    app(RefundService::class)->refund($payment, 'Refund beside a part-refunded charge.');

    expect($withdrawal->fresh()->requires_review)->toBeTrue();
});

it('drops refunded paid admin grants from withdrawable balance', function (): void {
    Queue::fake();

    $admin = User::factory()->admin()->create();
    $target = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    $this->actingAs($admin);

    $subscription = app(AdminSubscriptionManagementService::class)->createForUser($target, [
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'admin',
        'payment_amount' => '500',
    ]);

    $payment = Payment::query()
        ->where('subscription_id', $subscription->getKey())
        ->whereHas('provider', fn ($query) => $query->where('code', 'admin_grant'))
        ->firstOrFail();

    expect(app(WithdrawalManagementService::class)->availableBalance())->toBe(49_500);

    app(RefundService::class)->refund($payment, 'Reverse a paid admin grant.');

    expect($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and($payment->fresh()->refunded_at)->not->toBeNull()
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Refunded)
        ->and(app(WithdrawalManagementService::class)->availableBalance())->toBe(0);
});

it('forbids operators from refunding payments without the payments_manage permission', function (): void {
    ['payment' => $payment] = refundablePaymentFixture();

    $operator = User::factory()->create();
    $operator->assignRole(config('admin.roles.operator'));

    $this->actingAs($operator);

    expect($operator->hasAdminPermission(config('admin.permissions.subscriptions_manage')))->toBeTrue()
        ->and($operator->hasAdminPermission(config('admin.permissions.payments_manage')))->toBeFalse()
        ->and(Gate::forUser($operator)->allows('refund', $payment))->toBeFalse()
        ->and(fn () => app(RefundService::class)->refund($payment, 'Operator refund should be blocked.'))
        ->toThrow(AuthorizationException::class);
});

it('allows admins with payments_manage to refund payments', function (): void {
    ['admin' => $admin, 'payment' => $payment] = refundablePaymentFixture();

    $this->actingAs($admin);

    expect($admin->hasAdminPermission(config('admin.permissions.payments_manage')))->toBeTrue()
        ->and(Gate::forUser($admin)->allows('refund', $payment))->toBeTrue();

    $refund = app(RefundService::class)->refund($payment, 'Admin refund is permitted.');

    expect($refund->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded);
});

it('allows superadmins to refund payments', function (): void {
    ['payment' => $payment] = refundablePaymentFixture();

    $superadmin = User::factory()->create();
    $superadmin->assignRole(config('admin.roles.superadmin'));

    $this->actingAs($superadmin);

    expect($superadmin->hasAdminPermission(config('admin.permissions.payments_manage')))->toBeTrue()
        ->and(Gate::forUser($superadmin)->allows('refund', $payment))->toBeTrue();

    $refund = app(RefundService::class)->refund($payment, 'Superadmin refund is permitted.');

    expect($refund->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded);
});

it('refuses a manual Paynet refund without an approved support request', function (): void {
    ['admin' => $admin, 'payment' => $payment, 'subscription' => $subscription] = refundablePaymentFixture('paynet');

    $this->actingAs($admin);

    expect(fn () => app(RefundService::class)->refund($payment, 'Direct Paynet refund must be refused.'))
        ->toThrow(ValidationException::class, (string) __('admin.payments.errors.not_refundable'))
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($payment->fresh()->refunded_at)->toBeNull()
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(0)
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Active);
});

it('never contacts an uncertified refund provider and holds the refund for manual review', function (string $provider): void {
    ['admin' => $admin, 'customer' => $customer, 'payment' => $payment, 'subscription' => $subscription] = refundablePaymentFixture($provider);
    config([
        'edugames.payments.'.$provider.'.refund_contract_certified' => false,
        'edugames.payments.'.$provider.'.refund_url' => 'https://'.$provider.'.example.test/refunds',
        'edugames.payments.'.$provider.'.service_id' => 'service-1',
        'edugames.payments.'.$provider.'.merchant_id' => 'merchant-1',
        'edugames.payments.'.$provider.'.secret_key' => 'test-secret',
        'edugames.payments.'.$provider.'.basic_auth_username' => 'user',
        'edugames.payments.'.$provider.'.basic_auth_password' => 'pass',
    ]);
    Http::fake();
    $this->actingAs($admin);

    // Paynet refunds are gated on an approved support request; the gateway behaviour
    // under test here begins after that gate, so the case supplies one.
    $supportRequest = $provider === 'paynet'
        ? RefundRequest::query()->create([
            'payment_id' => $payment->getKey(),
            'user_id' => $customer->getKey(),
            'status' => RefundRequest::STATUS_APPROVED,
            'reason' => 'Support approved the reversal.',
            'requested_at' => now(),
            'approved_at' => now(),
        ])
        : null;

    $refund = app(RefundService::class)->refund($payment, 'Contract is not certified yet.', null, null, $supportRequest);

    expect($refund->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and(data_get($refund->payload, 'gateway.review_reason'))->toBe('provider_contract_uncertified')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Active);

    Http::assertNothingSent();
})->with(['click', 'paynet']);

it('refuses a second lifetime refund in the admin panel, not only on the provider path', function (): void {
    ['admin' => $admin, 'customer' => $customer, 'provider' => $provider, 'payment' => $payment] = refundablePaymentFixture();

    Payment::query()->create([
        'public_id' => 'refund-payment-000',
        'user_id' => $customer->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => 50000,
        'currency' => 'UZS',
        'status' => PaymentStatus::Refunded->value,
        'external_transaction_id' => 'charge-000',
    ]);

    $this->actingAs($admin);

    expect(fn () => app(RefundService::class)->refund($payment, 'Second lifetime refund.'))
        ->toThrow(ValidationException::class);

    expect($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and(PaymentTransaction::query()
            ->where('payment_id', $payment->getKey())
            ->where('type', 'refund')
            ->exists())->toBeFalse();
});

it('returns a refunded subscription to the free plan so no fresh free month is minted', function (): void {
    ['admin' => $admin, 'customer' => $customer, 'payment' => $payment, 'subscription' => $subscription] = refundablePaymentFixture();

    $this->actingAs($admin);

    app(RefundService::class)->refund($payment, 'Full reversal.');

    $freePlanId = (int) Plan::query()->where('code', FreeSubscriptionService::PLAN_CODE)->value('id');
    $refunded = $subscription->fresh();

    expect((int) $refunded->plan_id)->toBe($freePlanId)
        ->and($refunded->statusValue())->toBe(SubscriptionStatus::Refunded->value)
        ->and($refunded->current_period_ends_at->isFuture())->toBeFalse()
        ->and((bool) $refunded->auto_renew)->toBeFalse();

    app(FreeSubscriptionService::class)->ensure($customer->fresh());

    expect(Subscription::query()->where('user_id', $customer->getKey())->count())->toBe(1);
});

/**
 * ARCH-64. Refund §1 publishes that refunding one renewal charge does not cancel the
 * subscription: it continues and the next renewal charge is made as scheduled. The
 * settlement therefore records the money and leaves the plan, status, period, auto-renew
 * flag and provider linkage untouched, and sends no cancellation to the provider.
 */
it('records a renewal-cycle refund without ending the subscription or cancelling it at the provider', function (): void {
    ['admin' => $admin, 'payment' => $payment, 'subscription' => $subscription, 'plan' => $plan]
        = refundablePaymentFixture();

    // The seed migration already holds the provider row, so the rail is adopted onto the
    // fixture rather than created a second time.
    $railProvider = LemonSqueezyTestSupport::configure();
    config(['edugames.payments.lemon_squeezy.refund_contract_certified' => true]);
    LemonSqueezyTestSupport::linkProviderSubscription($subscription);

    $payment->forceFill(['provider_id' => $railProvider->getKey()])->save();
    PaymentTransaction::query()
        ->where('payment_id', $payment->getKey())
        ->where('type', 'charge')
        ->update([
            'provider_id' => $railProvider->getKey(),
            'payload' => json_encode(['data' => ['type' => 'orders', 'id' => '1001']]),
        ]);

    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $payment->user_id,
        'plan_id' => $plan->getKey(),
        'provider_id' => $payment->provider_id,
        'amount_minor' => (int) $payment->amount_minor,
        'currency' => 'UZS',
        'status' => 'paid',
        'metadata' => ['renewal_origin' => true],
    ]);
    $payment->forceFill(['payment_intent_id' => $intent->getKey()])->save();

    Http::fake([
        'api.lemonsqueezy.com/v1/orders/1001/refund' => Http::response([
            'data' => ['id' => '9001', 'attributes' => ['refunded' => true]],
        ], 200),
        '*' => Http::response([], 200),
    ]);

    $this->actingAs($admin);

    $refund = app(RefundService::class)->refund($payment->fresh(), 'Renewal cycle returned.');

    $settled = $subscription->fresh();

    expect($refund->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and($payment->fresh()->refunded_at)->not->toBeNull()
        // The published sentence, asserted field by field.
        ->and((int) $settled->plan_id)->toBe((int) $plan->getKey())
        ->and($settled->statusValue())->toBe(SubscriptionStatus::Active->value)
        ->and($settled->current_period_ends_at->isFuture())->toBeTrue()
        ->and($settled->ends_at->isFuture())->toBeTrue()
        ->and((bool) $settled->auto_renew)->toBeTrue()
        ->and($settled->cancelled_at)->toBeNull()
        ->and($settled->provider_subscription_id)->toBe('sub-2001');

    Http::assertNotSent(fn (Request $request): bool => $request->method() === 'DELETE');
});

/**
 * The sibling branch must not move: a payment the buyer initiated still forfeits the
 * access it bought, so absence of the renewal marker keeps today's full reversal.
 */
it('still ends the subscription when the refunded payment carries no renewal marker', function (): void {
    ['admin' => $admin, 'payment' => $payment, 'subscription' => $subscription] = refundablePaymentFixture();

    $this->actingAs($admin);

    app(RefundService::class)->refund($payment, 'First charge returned.');

    $settled = $subscription->fresh();

    expect($settled->statusValue())->toBe(SubscriptionStatus::Refunded->value)
        ->and($settled->current_period_ends_at->isFuture())->toBeFalse()
        ->and((bool) $settled->auto_renew)->toBeFalse();
});

/**
 * `finalize()` runs after the gateway has already returned the money, so it cannot refuse
 * the way the reversal path does when the free plan row is missing. The degraded write it
 * used instead left the paid `plan_id` **and** a future period end — the row that mints a
 * fresh free month on every lapse for the whole refunded term. It is inert only while the
 * plan table stays broken; restoring the row later arms it.
 */
it('closes the refunded period even when the free plan row is missing', function (): void {
    ['admin' => $admin, 'customer' => $customer, 'payment' => $payment, 'subscription' => $subscription] = refundablePaymentFixture();

    $paidPlanId = (int) $subscription->plan_id;
    Plan::query()->where('code', FreeSubscriptionService::PLAN_CODE)->delete();

    $this->actingAs($admin);

    app(RefundService::class)->refund($payment, 'Full reversal.');

    $refunded = $subscription->fresh();

    expect($refunded->statusValue())->toBe(SubscriptionStatus::Refunded->value)
        ->and($refunded->current_period_ends_at->isFuture())->toBeFalse()
        ->and($refunded->ends_at->isFuture())->toBeFalse()
        ->and((bool) $refunded->auto_renew)->toBeFalse()
        // The one field that needs the row it could not find.
        ->and((int) $refunded->plan_id)->toBe($paidPlanId);
});

/**
 * The row above must stay inert once the plan table is repaired: a closed period is what
 * stops `isEligibleForGrant()` electing it as the latest subscription for the rest of the
 * term, so the account lands on one free period rather than a new one per lapse.
 */
it('leaves that row unable to mint a second free period once the plan is restored', function (): void {
    ['admin' => $admin, 'customer' => $customer, 'payment' => $payment] = refundablePaymentFixture();

    $freePlan = Plan::query()->where('code', FreeSubscriptionService::PLAN_CODE)->firstOrFail();
    $freeAttributes = $freePlan->getAttributes();
    $freePlan->delete();

    $this->actingAs($admin);
    app(RefundService::class)->refund($payment, 'Full reversal.');

    Plan::query()->create(Arr::except($freeAttributes, ['id']));

    app(FreeSubscriptionService::class)->ensure($customer->fresh());
    app(FreeSubscriptionService::class)->ensure($customer->fresh());

    expect(Subscription::query()->where('user_id', $customer->getKey())->count())->toBe(2);
});

/**
 * DB-09: the provider recorder locks `payments` and then the refund rows, so a finalize
 * that locks the refund row first is the other half of a deadlock. SQLite holds no row
 * locks, so the evidence is the compiled statement order under the lock-marking grammar.
 */
it('locks the payment row before the refund row when a refund is finalized', function (): void {
    ['admin' => $admin, 'payment' => $payment] = refundablePaymentFixture();
    $this->actingAs($admin);

    $refund = null;
    $locked = RowLockQueryLog::locked(RowLockQueryLog::capture(function () use (&$refund, $payment): void {
        $refund = app(RefundService::class)->refund($payment, 'Lock order proof.');
    }));

    $refundRowLocks = array_keys(array_filter(
        $locked,
        fn (string $sql): bool => str_contains($sql, 'from "payment_transactions" where "payment_transactions"."id" = ?'),
    ));
    $paymentRowLocks = array_keys(array_filter(
        $locked,
        fn (string $sql): bool => str_contains($sql, 'from "payments" where "payments"."id" = ?'),
    ));

    // prepareRefund() locks the payment once; finalize() is the only path that locks the
    // refund row by key, and it must have taken the payment row before it.
    expect($refund?->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and($refundRowLocks)->toHaveCount(1)
        ->and($paymentRowLocks)->toHaveCount(2)
        ->and(max($paymentRowLocks))->toBeLessThan($refundRowLocks[0]);
});

/**
 * ARCH-10 (`2026-09-25-qa-02.md` QA-02): a provider event can settle the refund while the
 * gateway call is still in flight. The finalize that follows finds the row terminal and leaves
 * the first settlement's proof alone: no second `external_id`, no second audit.
 */
it('keeps the settlement a provider event recorded while the gateway call was in flight', function (): void {
    ['admin' => $admin, 'payment' => $payment] = refundablePaymentFixture('click');
    $this->actingAs($admin);
    config([
        'edugames.payments.click.refund_url' => 'https://click.example.test/refunds',
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.merchant_id' => 'merchant-1',
        'edugames.payments.click.secret_key' => 'test-secret',
    ]);

    Http::fake(function (Request $request) use ($payment) {
        PaymentTransaction::query()
            ->where('payment_id', $payment->getKey())
            ->where('type', 'refund')
            ->update(['status' => RefundGatewayResult::REFUNDED, 'external_id' => 'settled-by-provider-event']);

        return Http::response(['status' => 'refunded', 'refund_id' => 'gateway-late-answer']);
    });

    $refund = app(RefundService::class)->refund($payment, 'Refund raced by a provider event.');

    expect($refund->fresh()->external_id)->toBe('settled-by-provider-event')
        ->and(AdminAuditLog::query()->where('action', 'payment.refunded')->count())->toBe(0);
});
