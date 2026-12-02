<?php

use App\Enums\PaymentStatus;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\Billing\Refunds\RefundEligibility;
use App\Services\Billing\Refunds\RefundGatewayResult;
use App\Services\Billing\RefundService;
use App\Services\Billing\SupportRefundRequestService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\Feature\Billing\RefundRequestTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    config()->set('broadcasting.default', 'null');
});

/**
 * @return array{request: RefundRequest, customer: User, payment: Payment}
 */
function settleSupportRefund(string $channel): array
{
    $reviewer = RefundRequestTestSupport::reviewer();
    $provider = $channel === 'gateway' ? 'click' : 'paynet';

    if ($channel === 'gateway') {
        config([
            'edugames.payments.click.refund_contract_certified' => true,
            'edugames.payments.click.refund_url' => 'https://click.example.test/refunds',
            'edugames.payments.click.service_id' => 'service-1',
            'edugames.payments.click.merchant_id' => 'merchant-1',
            'edugames.payments.click.secret_key' => 'test-secret',
        ]);
        Http::fake(['https://click.example.test/refunds' => Http::response(['status' => 'refunded', 'refund_id' => 'click-refund-161'])]);
    } else {
        Http::fake();
    }

    ['request' => $request, 'payment' => $payment, 'user' => $customer] = RefundRequestTestSupport::pendingRequest(providerCode: $provider);
    test()->actingAs($reviewer);

    $approved = app(SupportRefundRequestService::class)->approve($reviewer, $request, 'Sabab asosli, tasdiqlandi.');
    $refund = $approved->refundTransaction;

    match ($channel) {
        'hand transfer' => app(RefundService::class)->settleManually($refund, 'BANK-REF-2026-161'),
        'provider confirmation' => (function () use ($refund, $reviewer): void {
            $refund->forceFill(['payload' => array_merge($refund->payload ?: [], ['stale_processing' => ['detected_at' => now()->toIso8601String()]])])->save();
            app(RefundService::class)->confirmStaleSettlement($reviewer, $refund->fresh(), 'paynet-reversal-161');
        })(),
        'gateway' => null,
    };

    expect($payment->fresh()->status)->toBe(PaymentStatus::Refunded);

    return ['request' => $request->fresh(), 'customer' => $customer, 'payment' => $payment];
}

it('frees the open-request slot once the support refund settles', function (string $channel): void {
    ['request' => $request, 'customer' => $customer] = settleSupportRefund($channel);
    ['payment' => $renewal] = RefundRequestTestSupport::renewalScenario(user: $customer);

    $opened = app(SupportRefundRequestService::class)->submit($customer, $renewal->public_id, 'Avtomatik yechib olingan, qaytaring.');

    expect($opened->status)->toBe(RefundRequest::STATUS_PENDING)
        ->and((int) DB::table('refund_requests')->where('id', $opened->getKey())->value('open_user_id'))->toBe((int) $customer->getKey())
        ->and($request->fresh()->status)->toBe(RefundRequest::STATUS_REFUNDED)
        ->and(DB::table('refund_requests')->where('id', $request->getKey())->value('open_user_id'))->toBeNull();
})->with([
    'a hand transfer' => ['hand transfer'],
    'a gateway refund' => ['gateway'],
    'a provider confirmation' => ['provider confirmation'],
]);

it('shows a settled request as refunded on the payer history page', function (): void {
    ['customer' => $customer] = settleSupportRefund('hand transfer');

    $html = $this->actingAs($customer)
        ->get('/uz/payments')
        ->assertOk()
        ->getContent();

    $document = new DOMDocument;
    libxml_use_internal_errors(true);
    $document->loadHTML('<?xml encoding="UTF-8">'.$html);
    libxml_clear_errors();
    $refundLine = trim((string) (new DOMXPath($document))->query('//ul[@data-payment-list]/li//*[@data-refund-status]')->item(0)?->textContent);

    expect($refundLine)->toBe(__('billing.refund_request.status.refunded', [], 'uz'));
});

it('still refuses a second customer-initiated refund once the slot is free', function (): void {
    ['customer' => $customer] = settleSupportRefund('hand transfer');
    ['payment' => $second] = RefundRequestTestSupport::scenario(user: $customer);

    expect(app(SupportRefundRequestService::class)->eligibility($customer, $second)->code)
        ->toBe(RefundEligibility::CODE_ALLOWANCE_SPENT)
        ->and(fn () => app(SupportRefundRequestService::class)->submit($customer, $second->public_id, 'Yana qaytaring.'))
        ->toThrow(ValidationException::class, __('billing.refund_request.errors.'.RefundEligibility::CODE_ALLOWANCE_SPENT));

    expect(RefundRequest::query()->where('payment_id', $second->getKey())->exists())->toBeFalse();
});

it('marks only requests whose refund already settled as refunded when the data migration runs', function (): void {
    $reviewer = RefundRequestTestSupport::reviewer();

    $settledByPayment = RefundRequestTestSupport::scenario(status: PaymentStatus::Refunded->value);
    $settledByPaymentId = RefundRequestTestSupport::insertRawRequest($settledByPayment['user'], $settledByPayment['payment'], RefundRequest::STATUS_APPROVED);

    $settledByRow = RefundRequestTestSupport::scenario();
    $settledRow = PaymentTransaction::query()->create([
        'payment_id' => $settledByRow['payment']->getKey(),
        'provider_id' => $settledByRow['provider']->getKey(),
        'type' => 'refund',
        'idempotency_key' => 'slot-release-settled-row',
        'status' => RefundGatewayResult::REFUNDED,
        'amount_minor' => (int) $settledByRow['payment']->amount_minor,
        'payload' => ['reason' => 'Settled before the migration.'],
    ]);
    $settledByRowId = RefundRequestTestSupport::insertRawRequest($settledByRow['user'], $settledByRow['payment'], RefundRequest::STATUS_APPROVED);
    DB::table('refund_requests')->where('id', $settledByRowId)->update(['refund_transaction_id' => $settledRow->getKey()]);

    $held = RefundRequestTestSupport::approvedRequestWithoutRefund($reviewer);
    $pending = RefundRequestTestSupport::pendingRequest();
    $rejected = RefundRequestTestSupport::scenario(status: PaymentStatus::Refunded->value);
    $rejectedId = RefundRequestTestSupport::insertRawRequest($rejected['user'], $rejected['payment'], RefundRequest::STATUS_REJECTED);

    $migration = require database_path('migrations/2026_10_09_120000_close_settled_refund_requests.php');
    $migration->up();

    $statusOf = fn (int $id): string => (string) DB::table('refund_requests')->where('id', $id)->value('status');
    $openOf = fn (int $id): mixed => DB::table('refund_requests')->where('id', $id)->value('open_user_id');

    expect($statusOf($settledByPaymentId))->toBe(RefundRequest::STATUS_REFUNDED)
        ->and($openOf($settledByPaymentId))->toBeNull()
        ->and($statusOf($settledByRowId))->toBe(RefundRequest::STATUS_REFUNDED)
        ->and($openOf($settledByRowId))->toBeNull()
        ->and($statusOf((int) $held['request']->getKey()))->toBe(RefundRequest::STATUS_APPROVED)
        ->and((int) $openOf((int) $held['request']->getKey()))->toBe((int) $held['user']->getKey())
        ->and($statusOf((int) $pending['request']->getKey()))->toBe(RefundRequest::STATUS_PENDING)
        ->and($statusOf($rejectedId))->toBe(RefundRequest::STATUS_REJECTED);

    $migration->up();

    expect($statusOf($settledByPaymentId))->toBe(RefundRequest::STATUS_REFUNDED)
        ->and($statusOf((int) $held['request']->getKey()))->toBe(RefundRequest::STATUS_APPROVED);
});
