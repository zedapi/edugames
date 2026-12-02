<?php

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\AdminAuditLog;
use App\Models\PaymentTransaction;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\BillingInvariantMonitor;
use App\Services\Billing\Refunds\RefundGatewayResult;
use App\Services\Billing\RefundService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Billing\LemonSqueezyTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    LemonSqueezyTestSupport::configure();
    LemonSqueezyTestSupport::fakeCheckoutApi();
    // A settlement may cancel a provider subscription; nothing else may leave the process.
    Http::fake(['api.lemonsqueezy.com/*' => Http::response(['data' => []], 200)]);
});

/**
 * A settled Lemon Squeezy order with one refund row this platform opened and could not
 * complete: the gateway is uncertified, so the operator issues the refund in the provider
 * dashboard and the provider's own event is the first proof that the money moved.
 *
 * @return array{payment: \App\Models\Payment, subscription: Subscription, refund: PaymentTransaction, orderId: string}
 */
function settlementWindowFixture(string $orderId = 'order-window-1'): array
{
    $admin = User::factory()->admin()->create();
    $user = User::factory()->create(['email_verified_at' => now()]);
    $intent = LemonSqueezyTestSupport::startCheckout($user, 'premium');
    LemonSqueezyTestSupport::post(test(), LemonSqueezyTestSupport::orderCreated($intent, [], [], $orderId))
        ->assertOk()->assertJsonPath('result', 'activated');

    $payment = $intent->fresh()->payment;
    $subscription = Subscription::query()->where('user_id', $user->getKey())->firstOrFail();

    test()->actingAs($admin);
    $refund = app(RefundService::class)->refund($payment, 'Support approved; issued in the provider dashboard.');

    expect($refund->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and(data_get($refund->payload, 'gateway.review_reason'))->toBe('provider_contract_uncertified');

    return compact('payment', 'subscription', 'refund', 'orderId');
}

/**
 * CR-01 / DB-05: the provider's echo of a refund this platform had already opened settles
 * that row instead of inserting a second one, so the money is recorded once and the
 * operator's later hand settlement finds the row terminal.
 */
it('settles the pending local refund from the provider echo and makes the manual settlement a no-op', function (string $event): void {
    ['payment' => $payment, 'subscription' => $subscription, 'refund' => $refund, 'orderId' => $orderId] = settlementWindowFixture();
    $amount = (int) $payment->amount_minor;

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::refundEvent($event, $orderId, $amount, $amount))
        ->assertOk()->assertJsonPath('result', 'refund_recorded');

    $rows = PaymentTransaction::query()->where('payment_id', $payment->getKey())->where('type', 'refund')->get();
    $settled = $rows->first();

    expect($rows)->toHaveCount(1)
        ->and($settled->is($refund))->toBeTrue()
        ->and($settled->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and($settled->external_id)->toBe('refund:'.$orderId.':'.$amount)
        ->and($settled->idempotency_key)->toBe($refund->idempotency_key)
        ->and(data_get($settled->payload, 'origin'))->toBe(RefundService::REFUND_ORIGIN_PROVIDER_WEBHOOK)
        ->and(data_get($settled->payload, 'provider_settlement.idempotency_key'))->toBe('lemon_squeezy:refund:'.$orderId.':'.$amount)
        ->and(app(BillingInvariantMonitor::class)->snapshot()['over_refunded_payments'])->toBe(0)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        // The row was this platform's own decision, so its settlement ends the access the
        // payment bought, exactly as the hand settlement of that row did before.
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Refunded)
        ->and(AdminAuditLog::query()->where('action', 'payment.refunded')->count())->toBe(1);

    $manual = app(RefundService::class)->settleManually($refund->fresh(), 'LS-DASHBOARD-1');

    expect($manual->is($refund))->toBeTrue()
        ->and($manual->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and($manual->external_id)->toBe('refund:'.$orderId.':'.$amount)
        ->and(PaymentTransaction::query()->where('payment_id', $payment->getKey())->where('type', 'refund')->count())->toBe(1)
        ->and(AdminAuditLog::query()->where('action', 'payment.refund_settled_manually')->count())->toBe(0)
        ->and(AdminAuditLog::query()->where('action', 'payment.refunded')->count())->toBe(1)
        ->and(app(BillingInvariantMonitor::class)->snapshot()['over_refunded_payments'])->toBe(0);

    expect(fn () => app(RefundService::class)->retryPending($refund->fresh()))->toThrow(ValidationException::class);
})->with(['order_refunded', 'subscription_payment_refunded']);

/**
 * The same window for a row still `processing`: the provider's event can arrive before
 * the gateway's own answer, and that answer then finds the row terminal.
 */
it('settles a local refund still processing at the gateway from the provider echo', function (): void {
    ['payment' => $payment, 'refund' => $refund, 'orderId' => $orderId] = settlementWindowFixture('order-window-2');
    $amount = (int) $payment->amount_minor;
    $refund->forceFill(['status' => 'processing'])->save();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::refundEvent('order_refunded', $orderId, $amount, $amount))
        ->assertOk()->assertJsonPath('result', 'refund_recorded');

    expect(PaymentTransaction::query()->where('payment_id', $payment->getKey())->where('type', 'refund')->count())->toBe(1)
        ->and($refund->fresh()->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and($refund->fresh()->external_id)->toBe('refund:'.$orderId.':'.$amount)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and(app(BillingInvariantMonitor::class)->snapshot()['over_refunded_payments'])->toBe(0);
});

/**
 * A partial provider refund against a full local row is not that row's settlement:
 * recording the row would claim more than the provider moved. It is inserted as before,
 * the open row is left for the operator, and the mismatch is reported at `error`.
 */
it('inserts a partial provider refund beside a full local row and reports the mismatch', function (): void {
    ['payment' => $payment, 'refund' => $refund, 'orderId' => $orderId] = settlementWindowFixture('order-window-3');
    $amount = (int) $payment->amount_minor;
    $partial = intdiv($amount, 2);

    Log::spy();

    LemonSqueezyTestSupport::post($this, LemonSqueezyTestSupport::refundEvent('order_refunded', $orderId, $partial, $amount))
        ->assertOk()->assertJsonPath('result', 'refund_recorded');

    Log::shouldHaveReceived('error')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'billing.refund.settlement_window_mismatch'
            && (int) ($context['recorded_minor'] ?? 0) === $partial
            && ($context['open_refund_transaction_ids'] ?? null) === [$refund->getKey()])
        ->once();

    $rows = PaymentTransaction::query()->where('payment_id', $payment->getKey())->where('type', 'refund')->orderBy('id')->get();

    expect($rows)->toHaveCount(2)
        ->and($rows->first()->is($refund))->toBeTrue()
        ->and($rows->first()->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and((int) $rows->last()->amount_minor)->toBe($partial)
        ->and($rows->last()->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid);
});
