<?php

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Filament\Resources\RefundRequests\Pages\ListRefundRequests;
use App\Models\AdminAuditLog;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\RefundRequest;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\RefundRules;
use App\Services\Billing\Refunds\RefundEligibility;
use App\Services\Billing\Refunds\RefundGatewayResult;
use App\Services\Billing\RefundService;
use App\Services\Billing\SupportRefundRequestService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Feature\Billing\RefundRequestTestSupport;
use Tests\Feature\Billing\RowLockQueryLog;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    config([
        'edugames.payments.click.refund_contract_certified' => true,
        'edugames.payments.click.refund_url' => '',
        'edugames.payments.click.service_id' => '',
        'edugames.payments.click.merchant_id' => '',
        'edugames.payments.click.secret_key' => '',
    ]);
});

/**
 * @return array{admin: User, customer: User, provider: PaymentProvider, payment: Payment, subscription: Subscription}
 */
function serializedRefundFixture(): array
{
    $admin = User::factory()->admin()->create();
    $customer = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->create(['code' => 'click', 'name' => 'Click', 'is_active' => true]);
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
        'public_id' => 'serialized-refund-001',
        'user_id' => $customer->getKey(),
        'plan_id' => $plan->getKey(),
        'subscription_id' => $subscription->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => 100000,
        'currency' => 'UZS',
        'status' => 'paid',
        'external_transaction_id' => 'serialized-charge-001',
    ]);
    PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => 'serialized-charge-001',
        'type' => 'charge',
        'status' => 'paid',
        'amount_minor' => 100000,
        'payload' => ['seeded' => true],
    ]);

    return compact('admin', 'customer', 'provider', 'payment', 'subscription');
}

function spendLifetimeRefundElsewhere(User $customer, PaymentProvider $provider): void
{
    Payment::query()->create([
        'public_id' => 'serialized-refund-000',
        'user_id' => $customer->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => 50000,
        'currency' => 'UZS',
        'status' => PaymentStatus::Refunded->value,
        'refunded_at' => now(),
        'external_transaction_id' => 'serialized-charge-000',
    ]);
}

function configureClickRefunds(): void
{
    config([
        'edugames.payments.click.refund_url' => 'https://click.example.test/refunds',
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.merchant_id' => 'merchant-1',
        'edugames.payments.click.secret_key' => 'test-secret',
    ]);
    Http::fake([
        'https://click.example.test/refunds' => Http::response(['status' => 'refunded', 'refund_id' => 'click-refund-late']),
    ]);
}

/**
 * @param  array<string, mixed>  $payload
 */
function staleRefundRow(Payment $payment, PaymentProvider $provider, array $payload = []): PaymentTransaction
{
    $row = PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => null,
        'type' => 'refund',
        'idempotency_key' => 'serialized-stale-001',
        'status' => RefundGatewayResult::PROCESSING,
        'amount_minor' => 100000,
        'payload' => ['reason' => 'Crashed after the gateway answered.', ...$payload],
    ]);
    DB::table('payment_transactions')->where('id', $row->getKey())->update(['updated_at' => now()->subHour()]);

    expect(app(RefundService::class)->reconcileStaleProcessing(30))->toBe(1);

    return $row->fresh() ?? $row;
}

it('refuses to retry a held refund once the account spent its lifetime refund on another payment', function (): void {
    ['admin' => $admin, 'customer' => $customer, 'provider' => $provider, 'payment' => $payment, 'subscription' => $subscription] = serializedRefundFixture();
    $this->actingAs($admin);

    $held = app(RefundService::class)->refund($payment, 'Held until the provider is configured.');
    expect($held->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW);

    spendLifetimeRefundElsewhere($customer, $provider);
    configureClickRefunds();

    expect(fn () => app(RefundService::class)->retryPending($held))
        ->toThrow(ValidationException::class, __('admin.payments.errors.refund_allowance_spent'));

    expect($held->fresh()->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Active);

    Http::assertNothingSent();
});

it('records a stale refund the operator confirmed at the provider, with its id and an audit row', function (): void {
    ['admin' => $admin, 'provider' => $provider, 'payment' => $payment, 'subscription' => $subscription] = serializedRefundFixture();
    $this->actingAs($admin);
    configureClickRefunds();

    $stale = staleRefundRow($payment, $provider);

    $settled = app(RefundService::class)->confirmStaleSettlement($admin, $stale, 'click-reversal-778');

    $audit = AdminAuditLog::query()->where('action', 'payment.refund_stale_confirmed')->sole();

    expect($settled->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and($settled->fresh()->external_id)->toBe('click-reversal-778')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Refunded)
        ->and((int) $audit->actor_user_id)->toBe((int) $admin->getKey())
        ->and(data_get($audit->context, 'refund_transaction_id'))->toBe($stale->getKey())
        ->and(data_get($audit->context, 'provider_refund_id_sha256'))->toBe(hash('sha256', 'click-reversal-778'));

    Http::assertNothingSent();
});

it('refuses to confirm a refund that is not a stale provider outcome', function (Closure $makeRow): void {
    ['admin' => $admin, 'provider' => $provider, 'payment' => $payment] = serializedRefundFixture();
    $this->actingAs($admin);

    $row = $makeRow($payment, $provider);
    $statusBefore = $row->fresh()->status;

    expect(fn () => app(RefundService::class)->confirmStaleSettlement($admin, $row, 'click-reversal-779'))
        ->toThrow(ValidationException::class, __('admin.payments.errors.refund_not_pending_review'));

    expect($row->fresh()->status)->toBe($statusBefore)
        ->and($row->fresh()->external_id)->toBeNull()
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and(AdminAuditLog::query()->where('action', 'payment.refund_stale_confirmed')->exists())->toBeFalse();
})->with([
    'held for configuration, never processed' => [fn (Payment $payment): PaymentTransaction => app(RefundService::class)->refund($payment, 'Held for configuration.')],
    'stale from a crashed hand settlement' => [fn (Payment $payment, PaymentProvider $provider): PaymentTransaction => staleRefundRow($payment, $provider, ['manual_claim' => ['claimed_at' => now()->toIso8601String()]])],
    'still processing' => [fn (Payment $payment, PaymentProvider $provider): PaymentTransaction => PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'type' => 'refund',
        'idempotency_key' => 'serialized-active-001',
        'status' => RefundGatewayResult::PROCESSING,
        'amount_minor' => 100000,
        'payload' => ['reason' => 'In flight.'],
    ])],
]);

it('records a stale provider refund even when the account spent its lifetime refund elsewhere', function (): void {
    ['admin' => $admin, 'customer' => $customer, 'provider' => $provider, 'payment' => $payment] = serializedRefundFixture();
    $this->actingAs($admin);

    $stale = staleRefundRow($payment, $provider);
    spendLifetimeRefundElsewhere($customer, $provider);

    $settled = app(RefundService::class)->confirmStaleSettlement($admin, $stale, 'click-reversal-780');

    expect($settled->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and($settled->fresh()->external_id)->toBe('click-reversal-780')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and(AdminAuditLog::query()->where('action', 'payment.refund_stale_confirmed')->count())->toBe(1);
});

it('locks the account row before the refund row when a stale provider refund is confirmed', function (): void {
    ['admin' => $admin, 'provider' => $provider, 'payment' => $payment] = serializedRefundFixture();
    $this->actingAs($admin);

    $stale = staleRefundRow($payment, $provider);

    $statements = array_values(RowLockQueryLog::locked(RowLockQueryLog::capture(
        fn () => app(RefundService::class)->confirmStaleSettlement($admin, $stale, 'click-reversal-783'),
    )));

    $accountLock = collect($statements)->search(fn (string $sql): bool => str_contains($sql, 'from "users" where "users"."id" = ?'));
    $refundLock = collect($statements)->search(fn (string $sql): bool => str_contains($sql, 'from "payment_transactions" where "payment_transactions"."id" = ?'));

    expect($stale->fresh()->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and($accountLock)->toBeInt()
        ->and($refundLock)->toBeInt()
        ->and($accountLock)->toBeLessThan($refundLock);
});

/**
 * SQLite holds no row locks, so serialization itself is unobservable here; the evidence is
 * that every path reading the lifetime allowance takes the account row lock before that read.
 */
it('locks the account row before it reads the lifetime allowance', function (string $path): void {
    ['admin' => $admin, 'provider' => $provider, 'payment' => $payment] = serializedRefundFixture();
    $this->actingAs($admin);
    $service = app(RefundService::class);

    $target = match ($path) {
        'prepareRefund' => null,
        'retryPending', 'settleManually' => $service->refund($payment, 'Held for configuration.'),
    };
    configureClickRefunds();

    $statements = array_values(RowLockQueryLog::capture(fn () => match ($path) {
        'prepareRefund' => $service->refund($payment, 'Lock order proof.'),
        'retryPending' => $service->retryPending($target),
        'settleManually' => $service->settleManually($target, 'BANK-REF-2026-1009'),
    }));

    $accountLock = collect($statements)->search(fn (string $sql): bool => str_contains($sql, 'from "users" where "users"."id" = ?')
        && str_contains($sql, RowLockQueryLog::MARKER));
    $allowanceRead = collect($statements)->search(fn (string $sql): bool => str_contains($sql, 'from "payments" where "user_id" = ?'));

    expect($allowanceRead)->toBeInt()
        ->and($accountLock)->toBeInt()
        ->and($accountLock)->toBeLessThan($allowanceRead);
})->with(['prepareRefund', 'retryPending', 'settleManually']);

it('locks the account row before the request row when an approved support refund is bound', function (): void {
    $reviewer = RefundRequestTestSupport::reviewer();
    ['request' => $request] = RefundRequestTestSupport::approvedRequestWithoutRefund($reviewer);
    $this->actingAs($reviewer);

    $statements = array_values(RowLockQueryLog::locked(RowLockQueryLog::capture(
        fn () => app(SupportRefundRequestService::class)->processApproved($reviewer, $request),
    )));

    $accountLock = collect($statements)->search(fn (string $sql): bool => str_contains($sql, 'from "users" where "users"."id" = ?'));
    $requestLock = collect($statements)->search(fn (string $sql): bool => str_contains($sql, 'from "refund_requests" where "refund_requests"."id" = ?'));

    expect($request->fresh()->refund_transaction_id)->not->toBeNull()
        ->and($accountLock)->toBeInt()
        ->and($requestLock)->toBeInt()
        ->and($accountLock)->toBeLessThan($requestLock);
});

it('offers the provider confirmation in the payments panel only for a stale refund and records it from there', function (): void {
    ['admin' => $admin, 'provider' => $provider, 'payment' => $payment] = serializedRefundFixture();
    $this->actingAs($admin, 'admin');
    Filament::setCurrentPanel('admin');

    $held = app(RefundService::class)->refund($payment, 'Held for configuration.');

    Livewire::test(ListPayments::class)
        ->assertActionHidden(TestAction::make('confirm_stale_refund')->table($payment))
        ->assertActionVisible(TestAction::make('retry_refund')->table($payment));

    $held->forceFill(['status' => RefundGatewayResult::PROCESSING])->save();
    DB::table('payment_transactions')->where('id', $held->getKey())->update(['updated_at' => now()->subHour()]);
    app(RefundService::class)->reconcileStaleProcessing(30);

    Livewire::test(ListPayments::class)
        ->assertActionHidden(TestAction::make('retry_refund')->table($payment))
        ->assertActionVisible(TestAction::make('confirm_stale_refund')->table($payment))
        ->callAction(TestAction::make('confirm_stale_refund')->table($payment), ['provider_refund_id' => 'click-reversal-782'])
        ->assertHasNoActionErrors();

    expect($held->fresh()->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and($held->fresh()->external_id)->toBe('click-reversal-782')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and(AdminAuditLog::query()->where('action', 'payment.refund_stale_confirmed')->count())->toBe(1);
});

it('swaps the manual settlement for the provider confirmation on a stale support refund', function (): void {
    $reviewer = RefundRequestTestSupport::reviewer();
    ['request' => $request] = RefundRequestTestSupport::approvedRequestWithoutRefund($reviewer);
    $this->actingAs($reviewer, 'admin');
    Filament::setCurrentPanel('admin');

    $refund = app(SupportRefundRequestService::class)->processApproved($reviewer, $request)->refundTransaction;

    Livewire::test(ListRefundRequests::class)
        ->assertActionVisible(TestAction::make('settle_manually')->table($request))
        ->assertActionHidden(TestAction::make('confirm_stale_refund')->table($request));

    $refund->forceFill(['status' => RefundGatewayResult::PROCESSING])->save();
    DB::table('payment_transactions')->where('id', $refund->getKey())->update(['updated_at' => now()->subHour()]);
    app(RefundService::class)->reconcileStaleProcessing(30);

    Livewire::test(ListRefundRequests::class)
        ->assertActionHidden(TestAction::make('settle_manually')->table($request))
        ->assertActionVisible(TestAction::make('confirm_stale_refund')->table($request));
});

/**
 * @param  array<string, mixed>  $overrides
 */
function otherPaymentOf(User $customer, PaymentProvider $provider, array $overrides = []): Payment
{
    return Payment::query()->create(array_merge([
        'public_id' => (string) Str::ulid(),
        'user_id' => $customer->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => 50000,
        'currency' => 'UZS',
        'status' => PaymentStatus::Paid->value,
        'paid_at' => now(),
    ], $overrides));
}

/**
 * @param  array<string, mixed>  $payload
 */
function refundRowOn(Payment $payment, string $status, array $payload = [], string $type = 'refund'): PaymentTransaction
{
    return PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $payment->provider_id,
        'type' => $type,
        'idempotency_key' => 'inflight-'.Str::lower(Str::random(10)),
        'status' => $status,
        'amount_minor' => (int) $payment->amount_minor,
        'payload' => ['reason' => 'Another payment of the account.', ...$payload],
    ]);
}

function supportRequestOn(Payment $payment, string $status): RefundRequest
{
    return RefundRequest::query()->create([
        'payment_id' => $payment->getKey(),
        'user_id' => $payment->user_id,
        'status' => $status,
        'reason' => 'Kurs ochilmadi.',
        'requested_at' => now(),
    ]);
}

function markRenewal(Payment $payment): Payment
{
    $intent = PaymentIntent::query()->create([
        'public_id' => (string) Str::ulid(),
        'user_id' => $payment->user_id,
        'provider_id' => $payment->provider_id,
        'amount_minor' => (int) $payment->amount_minor,
        'currency' => 'UZS',
        'status' => 'paid',
        'metadata' => ['renewal_origin' => true],
    ]);
    $payment->forceFill(['payment_intent_id' => $intent->getKey()])->save();

    return $payment->fresh() ?? $payment;
}

it('spends the lifetime refund while another payment of the account holds an open refund claim', function (Closure $claim): void {
    ['admin' => $admin, 'customer' => $customer, 'provider' => $provider, 'payment' => $payment] = serializedRefundFixture();
    $this->actingAs($admin);
    $claim(otherPaymentOf($customer, $provider));
    configureClickRefunds();

    expect(RefundRules::allowanceIsSpent($payment))->toBeTrue();

    expect(fn () => app(RefundService::class)->refund($payment, 'Second refund while the first is open.'))
        ->toThrow(ValidationException::class, __('admin.payments.errors.refund_allowance_spent'));

    expect($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and(PaymentTransaction::query()->where('payment_id', $payment->getKey())->where('type', 'refund')->exists())->toBeFalse();
    Http::assertNothingSent();
})->with([
    'gateway call in flight' => [fn (Payment $other) => refundRowOn($other, RefundGatewayResult::PROCESSING)],
    'hand transfer claimed' => [fn (Payment $other) => refundRowOn($other, RefundGatewayResult::PROCESSING, ['manual_claim' => ['claimed_at' => now()->toIso8601String()]])],
    'held for review' => [fn (Payment $other) => refundRowOn($other, RefundGatewayResult::PENDING_MANUAL_REVIEW)],
    'held with an unknown provider outcome' => [fn (Payment $other) => refundRowOn($other, RefundGatewayResult::PENDING_MANUAL_REVIEW, ['stale_processing' => ['moved_at' => now()->toIso8601String()]])],
    'support request approved, transfer not yet bound' => [fn (Payment $other) => supportRequestOn($other, RefundRequest::STATUS_APPROVED)],
]);

it('leaves the lifetime refund unspent when nothing open or settled stands on another money-moving payment', function (Closure $state): void {
    ['customer' => $customer, 'provider' => $provider, 'payment' => $payment] = serializedRefundFixture();

    $state($payment, $customer, $provider);

    expect(RefundRules::allowanceIsSpent($payment))->toBeFalse();
})->with([
    'a failed refund row' => [fn (Payment $payment, User $customer, PaymentProvider $provider) => refundRowOn(otherPaymentOf($customer, $provider), 'failed')],
    'a cancelled refund row' => [fn (Payment $payment, User $customer, PaymentProvider $provider) => refundRowOn(otherPaymentOf($customer, $provider), 'cancelled')],
    'a charge still processing' => [fn (Payment $payment, User $customer, PaymentProvider $provider) => refundRowOn(otherPaymentOf($customer, $provider), RefundGatewayResult::PROCESSING, type: 'charge')],
    'a pending support request' => [fn (Payment $payment, User $customer, PaymentProvider $provider) => supportRequestOn(otherPaymentOf($customer, $provider), RefundRequest::STATUS_PENDING)],
    'a rejected support request' => [fn (Payment $payment, User $customer, PaymentProvider $provider) => supportRequestOn(otherPaymentOf($customer, $provider), RefundRequest::STATUS_REJECTED)],
    'the claim on the payment under evaluation' => [fn (Payment $payment) => refundRowOn($payment, RefundGatewayResult::PROCESSING)],
    'a claim on a synthetic row' => [fn (Payment $payment, User $customer, PaymentProvider $provider) => refundRowOn(otherPaymentOf($customer, $provider, ['is_synthetic' => true]), RefundGatewayResult::PROCESSING)],
    'a claim on a zero-amount row' => [fn (Payment $payment, User $customer, PaymentProvider $provider) => refundRowOn(otherPaymentOf($customer, $provider, ['amount_minor' => 0]), RefundGatewayResult::PROCESSING)],
    'a claim on an admin grant' => [fn (Payment $payment, User $customer) => refundRowOn(otherPaymentOf($customer, PaymentProvider::query()->create(['code' => 'admin_grant', 'name' => 'Admin grant', 'is_active' => false])), RefundGatewayResult::PROCESSING)],
    'a claim on an automatic renewal' => [fn (Payment $payment, User $customer, PaymentProvider $provider) => refundRowOn(markRenewal(otherPaymentOf($customer, $provider)), RefundGatewayResult::PROCESSING)],
    'a claim on another account' => [fn (Payment $payment, User $customer, PaymentProvider $provider) => refundRowOn(otherPaymentOf(User::factory()->create(), $provider), RefundGatewayResult::PROCESSING)],
]);

it('counts open renewal refund claims against the rolling renewal cap', function (): void {
    ['customer' => $customer, 'provider' => $provider, 'payment' => $payment] = serializedRefundFixture();
    $renewal = markRenewal($payment);

    refundRowOn(markRenewal(otherPaymentOf($customer, $provider)), RefundGatewayResult::PROCESSING);
    expect(RefundRules::allowanceIsSpent($renewal))->toBeFalse();

    refundRowOn(markRenewal(otherPaymentOf($customer, $provider)), RefundGatewayResult::PENDING_MANUAL_REVIEW);
    expect(RefundRules::allowanceIsSpent($renewal))->toBeTrue();
});

it('lets the earlier of two held claims settle and refuses the later one', function (): void {
    ['admin' => $admin, 'customer' => $customer, 'provider' => $provider, 'payment' => $payment] = serializedRefundFixture();
    $this->actingAs($admin);
    $other = otherPaymentOf($customer, $provider);
    $earlier = refundRowOn($payment, RefundGatewayResult::PENDING_MANUAL_REVIEW);
    $later = refundRowOn($other, RefundGatewayResult::PENDING_MANUAL_REVIEW);
    configureClickRefunds();

    expect(fn () => app(RefundService::class)->retryPending($later))
        ->toThrow(ValidationException::class, __('admin.payments.errors.refund_allowance_spent'));

    $settled = app(RefundService::class)->retryPending($earlier);

    expect($settled->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and($later->fresh()->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and($other->fresh()->status)->toBe(PaymentStatus::Paid);
});

it('shows every listed payment the spent allowance while one of them holds an open refund claim', function (): void {
    ['customer' => $customer, 'provider' => $provider, 'payment' => $payment] = serializedRefundFixture();
    $payment->forceFill(['paid_at' => now()])->save();
    $claimed = otherPaymentOf($customer, $provider);
    refundRowOn($claimed, RefundGatewayResult::PROCESSING);
    $service = app(SupportRefundRequestService::class);

    $service->eligibility($customer, $claimed->fresh(['provider', 'intent', 'refundRequest']));
    $verdict = $service->eligibility($customer, $payment->fresh(['provider', 'intent', 'refundRequest']));

    expect($verdict->allowed)->toBeFalse()
        ->and($verdict->code)->toBe(RefundEligibility::CODE_ALLOWANCE_SPENT);
});

it('refuses a card number as the provider refund ID inline and settles with the shared toast from the payments panel', function (): void {
    ['admin' => $admin, 'payment' => $payment] = serializedRefundFixture();
    $this->actingAs($admin, 'admin');
    Filament::setCurrentPanel('admin');

    $held = app(RefundService::class)->refund($payment, 'Held for configuration.');
    $held->forceFill(['status' => RefundGatewayResult::PROCESSING])->save();
    DB::table('payment_transactions')->where('id', $held->getKey())->update(['updated_at' => now()->subHour()]);
    app(RefundService::class)->reconcileStaleProcessing(30);

    $action = TestAction::make('confirm_stale_refund')->table($payment);

    Livewire::test(ListPayments::class)
        ->callAction($action, ['provider_refund_id' => '4111 1111 1111 1111'])
        ->assertHasActionErrors(['provider_refund_id' => __('admin.payments.errors.provider_refund_id_invalid')])
        ->assertActionMounted($action)
        ->assertActionDataSet(['provider_refund_id' => '4111 1111 1111 1111'])
        ->setActionData(['provider_refund_id' => 'click-reversal-790'])
        ->callMountedAction()
        ->assertHasNoActionErrors()
        ->assertNotified(Notification::make()
            ->success()
            ->title(__('admin.refund_requests.settled_title'))
            ->body(__('admin.refund_requests.settled_body')));

    expect($held->fresh()->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and($held->fresh()->external_id)->toBe('click-reversal-790');
});

it('refuses a card number as the provider refund ID inline on a stale support refund', function (): void {
    $reviewer = RefundRequestTestSupport::reviewer();
    ['request' => $request] = RefundRequestTestSupport::approvedRequestWithoutRefund($reviewer);
    $this->actingAs($reviewer, 'admin');
    Filament::setCurrentPanel('admin');

    $refund = app(SupportRefundRequestService::class)->processApproved($reviewer, $request)->refundTransaction;
    $refund->forceFill(['status' => RefundGatewayResult::PROCESSING])->save();
    DB::table('payment_transactions')->where('id', $refund->getKey())->update(['updated_at' => now()->subHour()]);
    app(RefundService::class)->reconcileStaleProcessing(30);

    $action = TestAction::make('confirm_stale_refund')->table($request);

    Livewire::test(ListRefundRequests::class)
        ->callAction($action, ['provider_refund_id' => '4111-1111-1111-1111'])
        ->assertHasActionErrors(['provider_refund_id' => __('admin.payments.errors.provider_refund_id_invalid')])
        ->assertActionMounted($action)
        ->assertActionDataSet(['provider_refund_id' => '4111-1111-1111-1111']);

    expect($refund->fresh()->status)->not->toBe(RefundGatewayResult::REFUNDED);
});

it('locks the account row before the request row and the allowance read when a support refund is approved', function (): void {
    $reviewer = RefundRequestTestSupport::reviewer();
    ['request' => $request] = RefundRequestTestSupport::pendingRequest();
    $this->actingAs($reviewer);

    $statements = array_values(RowLockQueryLog::capture(
        fn () => app(SupportRefundRequestService::class)->approve($reviewer, $request, 'Tasdiqlandi.'),
    ));

    $accountLock = collect($statements)->search(fn (string $sql): bool => str_contains($sql, 'from "users" where "users"."id" = ?')
        && str_contains($sql, RowLockQueryLog::MARKER));
    $requestLock = collect($statements)->search(fn (string $sql): bool => str_contains($sql, 'from "refund_requests" where "refund_requests"."id" = ?')
        && str_contains($sql, RowLockQueryLog::MARKER));
    $allowanceRead = collect($statements)->search(fn (string $sql): bool => str_contains($sql, 'from "payments" where "user_id" = ?'));

    expect($request->fresh()->status)->toBe(RefundRequest::STATUS_APPROVED)
        ->and($accountLock)->toBeInt()
        ->and($requestLock)->toBeInt()
        ->and($allowanceRead)->toBeInt()
        ->and($accountLock)->toBeLessThan($requestLock)
        ->and($accountLock)->toBeLessThan($allowanceRead);
});

it('lets the earlier of an approved support request and a held refund on another payment settle and refuses the later one', function (string $first): void {
    $reviewer = RefundRequestTestSupport::reviewer();
    ['request' => $request, 'payment' => $approvedOn, 'user' => $customer] = RefundRequestTestSupport::approvedRequestWithoutRefund($reviewer);
    ['payment' => $heldOn] = RefundRequestTestSupport::scenario(user: $customer, providerCode: 'click');
    $held = refundRowOn($heldOn, RefundGatewayResult::PENDING_MANUAL_REVIEW);

    match ($first) {
        'request' => $request->forceFill(['approved_at' => now()->subMinutes(5)])->save(),
        'held refund' => DB::table('payment_transactions')->where('id', $held->getKey())->update(['created_at' => now()->subMinutes(5)]),
        'tie' => (function () use ($request, $held): void {
            $sharedSecond = now()->subMinutes(5)->startOfSecond();
            $request->forceFill(['approved_at' => $sharedSecond])->save();
            DB::table('payment_transactions')->where('id', $held->getKey())->update(['created_at' => $sharedSecond]);
        })(),
    };

    $this->actingAs($reviewer);
    $support = app(SupportRefundRequestService::class);
    $refunds = app(RefundService::class);

    if ($first === 'request') {
        expect(fn () => $refunds->settleManually($held->fresh(), 'BANK-REF-2026-1009'))
            ->toThrow(ValidationException::class, __('admin.payments.errors.refund_allowance_spent'));

        $bound = $support->processApproved($reviewer, $request->fresh())->refundTransaction;
        $settled = $refunds->settleManually($bound, 'BANK-REF-2026-1010');

        expect($settled->status)->toBe(RefundGatewayResult::REFUNDED)
            ->and($approvedOn->fresh()->status)->toBe(PaymentStatus::Refunded)
            ->and($held->fresh()->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
            ->and($heldOn->fresh()->status)->toBe(PaymentStatus::Paid);

        return;
    }

    expect(fn () => $support->processApproved($reviewer, $request->fresh()))
        ->toThrow(ValidationException::class);

    $settled = $refunds->settleManually($held->fresh(), 'BANK-REF-2026-1009');

    expect($settled->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and($heldOn->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and($request->fresh()->refund_transaction_id)->toBeNull()
        ->and($approvedOn->fresh()->status)->toBe(PaymentStatus::Paid);
})->with([
    'the approved request is earlier' => ['request'],
    'the held refund is earlier' => ['held refund'],
    'both claims share one second' => ['tie'],
]);

it('lets a settled support refund stop blocking a later held refund on the account while the lifetime allowance stays spent', function (bool $renewal): void {
    $reviewer = RefundRequestTestSupport::reviewer();
    ['request' => $request, 'payment' => $settledOn, 'user' => $customer] = RefundRequestTestSupport::approvedRequestWithoutRefund($reviewer);
    $request->forceFill(['approved_at' => now()->subDays(3)])->save();
    $this->actingAs($reviewer);

    $bound = app(SupportRefundRequestService::class)->processApproved($reviewer, $request->fresh())->refundTransaction;
    app(RefundService::class)->settleManually($bound, 'BANK-REF-2026-1011');

    expect($settledOn->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and($request->fresh()->status)->toBe(RefundRequest::STATUS_REFUNDED)
        ->and($request->fresh()->open_user_id)->toBeNull();

    ['payment' => $heldOn] = $renewal
        ? RefundRequestTestSupport::renewalScenario(user: $customer, providerCode: 'click')
        : RefundRequestTestSupport::scenario(user: $customer, providerCode: 'click');
    $held = refundRowOn($heldOn, RefundGatewayResult::PENDING_MANUAL_REVIEW);
    configureClickRefunds();

    if (! $renewal) {
        expect(fn () => app(RefundService::class)->retryPending($held->fresh()))
            ->toThrow(ValidationException::class, __('admin.payments.errors.refund_allowance_spent'));

        expect($held->fresh()->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
            ->and($heldOn->fresh()->status)->toBe(PaymentStatus::Paid);

        return;
    }

    $settled = app(RefundService::class)->retryPending($held->fresh());

    expect($settled->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and($heldOn->fresh()->status)->toBe(PaymentStatus::Refunded);
})->with([
    'a renewal refund is processed' => [true],
    'a buyer-initiated refund is still refused by the spent allowance' => [false],
]);
