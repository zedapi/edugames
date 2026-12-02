<?php

use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use App\Models\PaymentProvider;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\Billing\AdminSubscriptionManagementService;
use App\Services\Billing\RefundService;
use App\Services\Billing\WithdrawalManagementService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Illuminate\Validation\ValidationException;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.payments.settlement.no_fee_codes', ['', 'manual_test']);
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    Queue::fake();
});

function grantAdminSubscriptionWithAmount(User $admin, User $target, Plan $plan, int|float|string|null $paymentAmount = null): array
{
    test()->actingAs($admin);

    $subscription = app(AdminSubscriptionManagementService::class)->createForUser($target, [
        'plan_id' => $plan->getKey(),
        'status' => SubscriptionStatus::Active->value,
        'source' => 'admin',
        'payment_amount' => $paymentAmount,
    ]);

    $payment = Payment::query()
        ->where('subscription_id', $subscription->getKey())
        ->whereHas('provider', fn ($query) => $query->where('code', 'admin_grant'))
        ->first();

    return compact('subscription', 'payment');
}

function refundableCapturedPaymentFixture(int $amountMinor = 100_000): array
{
    $admin = User::factory()->admin()->create();
    $customer = User::factory()->create();
    $plan = Plan::query()->where('code', 'premium')->firstOrFail();
    $provider = PaymentProvider::query()->create([
        'code' => 'manual_test',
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
        'public_id' => 'withdraw-balance-payment-001',
        'user_id' => $customer->getKey(),
        'plan_id' => $plan->getKey(),
        'subscription_id' => $subscription->getKey(),
        'provider_id' => $provider->getKey(),
        'amount_minor' => $amountMinor,
        'currency' => 'UZS',
        'status' => 'paid',
        'external_transaction_id' => 'charge-withdraw-balance-001',
    ]);

    PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'external_id' => 'charge-withdraw-balance-001',
        'type' => 'charge',
        'status' => 'paid',
        'amount_minor' => $amountMinor,
        'payload' => ['seeded' => true],
    ]);

    return compact('admin', 'customer', 'plan', 'provider', 'subscription', 'payment');
}

it('counts admin grants with an explicit amount toward withdrawable balance', function (): void {
    $admin = User::factory()->admin()->create();
    $target = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    ['payment' => $payment] = grantAdminSubscriptionWithAmount($admin, $target, $plan, '500');

    expect($payment)->not->toBeNull()
        ->and((int) $payment->amount_minor)->toBe(50_000)
        ->and((bool) $payment->is_synthetic)->toBeFalse()
        ->and((int) $payment->fee_minor)->toBe(500)
        ->and(app(WithdrawalManagementService::class)->availableBalance())->toBe(49_500);
});

it('excludes admin grants without an explicit amount from withdrawable balance', function (): void {
    $admin = User::factory()->admin()->create();
    $target = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    ['payment' => $payment] = grantAdminSubscriptionWithAmount($admin, $target, $plan, null);

    expect($payment)->not->toBeNull()
        ->and((int) $payment->amount_minor)->toBe(0)
        ->and((bool) $payment->is_synthetic)->toBeTrue()
        ->and(app(WithdrawalManagementService::class)->availableBalance())->toBe(0);
});

it('drops fully refunded captured payments from withdrawable balance', function (): void {
    ['admin' => $admin, 'payment' => $payment] = refundableCapturedPaymentFixture();

    $this->actingAs($admin);

    app(RefundService::class)->refund($payment, 'Full admin reversal.');

    expect(app(WithdrawalManagementService::class)->availableBalance())->toBe(0);
});

it('adds captured charges and explicit admin grant payments together', function (): void {
    ['customer' => $customer] = refundableCapturedPaymentFixture();
    $admin = User::factory()->admin()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    grantAdminSubscriptionWithAmount($admin, $customer, $plan, '500');

    expect(app(WithdrawalManagementService::class)->availableBalance())->toBe(149_500);
});

it('blocks withdrawal requests that exceed the current withdrawable balance', function (): void {
    $admin = User::factory()->admin()->create();
    $target = User::factory()->create();
    $plan = Plan::query()->where('code', 'plus')->firstOrFail();

    grantAdminSubscriptionWithAmount($admin, $target, $plan, null);

    expect(fn () => app(WithdrawalManagementService::class)->create($admin, [
        'amount_minor' => '1',
        'status' => Withdrawal::STATUS_PENDING,
        'destination_type' => Withdrawal::DESTINATION_BANK_CARD,
        'destination_label' => 'Primary corporate card',
        'reference' => 'WDR-BAL-001',
    ]))->toThrow(ValidationException::class);
});
