<?php

use App\Enums\PaymentStatus;
use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Filament\Resources\RefundRequests\Pages\ListRefundRequests;
use App\Models\AdminAuditLog;
use App\Models\NotificationRecipient;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\RefundRequest;
use App\Models\User;
use App\Services\Billing\RefundRules;
use App\Services\Billing\Refunds\ClickRefundGateway;
use App\Services\Billing\Refunds\RefundGatewayResult;
use App\Services\Billing\RefundService;
use App\Services\Billing\SupportRefundRequestService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Feature\Billing\RefundRequestTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    config()->set('broadcasting.default', 'null');
    config([
        'edugames.payments.click.refund_contract_certified' => true,
        'edugames.payments.click.refund_url' => '',
        'edugames.payments.click.service_id' => '',
        'edugames.payments.click.merchant_id' => '',
        'edugames.payments.click.secret_key' => '',
    ]);
    Http::fake();
});

/**
 * @return array{reviewer: User, customer: User, held: PaymentTransaction, heldOn: Payment, other: Payment}
 */
function heldClickRefund(): array
{
    $reviewer = RefundRequestTestSupport::reviewer();
    ['payment' => $heldOn, 'user' => $customer] = RefundRequestTestSupport::scenario(providerCode: 'click');
    ['payment' => $other] = RefundRequestTestSupport::scenario(user: $customer, providerCode: 'click');

    test()->actingAs($reviewer);
    $held = app(RefundService::class)->refund($heldOn, 'Gateway is not configured yet.');

    return compact('reviewer', 'customer', 'held', 'heldOn', 'other');
}

it('releases the lifetime allowance when a held refund that moved no money is abandoned', function (): void {
    ['reviewer' => $reviewer, 'held' => $held, 'heldOn' => $heldOn, 'other' => $other] = heldClickRefund();

    expect($held->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and(data_get($held->payload, 'gateway.review_reason'))->toBe('provider_config_missing')
        ->and(RefundRules::allowanceIsSpent($other->fresh()))->toBeTrue();

    $abandoned = app(SupportRefundRequestService::class)->abandonHeldRefund($reviewer, $held, 'Customer withdrew the claim by phone.');

    $audit = AdminAuditLog::query()->where('action', 'payment.refund_abandoned')->sole();

    expect($abandoned->status)->toBe(RefundGatewayResult::ABANDONED)
        ->and($heldOn->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($heldOn->fresh()->refunded_at)->toBeNull()
        ->and(RefundRules::allowanceIsSpent($other->fresh()))->toBeFalse()
        ->and((int) $audit->actor_user_id)->toBe((int) $reviewer->getKey())
        ->and(data_get($audit->after, 'refund_status'))->toBe(RefundGatewayResult::ABANDONED)
        ->and(data_get($audit->before, 'refund_status'))->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW);

    $fresh = app(RefundService::class)->refund($heldOn->fresh(), 'Raised again after the abandonment.');

    expect($fresh->getKey())->not->toBe($held->getKey())
        ->and($fresh->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW);
});

it('declines the linked support request and frees its slot when its held refund is abandoned', function (): void {
    $reviewer = RefundRequestTestSupport::reviewer();
    ['request' => $request, 'payment' => $payment, 'user' => $customer] = RefundRequestTestSupport::pendingRequest();
    ['payment' => $renewal] = RefundRequestTestSupport::renewalScenario(user: $customer);
    $this->actingAs($reviewer);

    $approved = app(SupportRefundRequestService::class)->approve($reviewer, $request, 'Sabab asosli, tasdiqlandi.');
    $held = $approved->refundTransaction;

    expect($held->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and(RefundRules::allowanceIsSpent(RefundRequestTestSupport::scenario(user: $customer)['payment']))->toBeTrue();

    app(SupportRefundRequestService::class)->abandonHeldRefund($reviewer, $held, 'Payer asked to keep the plan.');

    $closed = $request->fresh();

    expect($held->fresh()->status)->toBe(RefundGatewayResult::ABANDONED)
        ->and($closed->status)->toBe(RefundRequest::STATUS_REJECTED)
        ->and($closed->rejected_at)->not->toBeNull()
        ->and($closed->review_reason)->toBe('Payer asked to keep the plan.')
        ->and(DB::table('refund_requests')->where('id', $closed->getKey())->value('open_user_id'))->toBeNull()
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and(RefundRules::allowanceIsSpent(RefundRequestTestSupport::scenario(user: $customer)['payment']))->toBeFalse()
        ->and(RefundRules::hasOpenRequest((int) $customer->getKey()))->toBeFalse()
        ->and(NotificationRecipient::query()->where('user_id', $customer->getKey())->count())->toBe(2)
        ->and(app(SupportRefundRequestService::class)->eligibility($customer, $renewal->fresh())->allowed)->toBeTrue();
});

it('refuses to abandon a stale refund whose provider outcome is unknown', function (array $payload): void {
    ['reviewer' => $reviewer, 'held' => $held, 'other' => $other] = heldClickRefund();
    $held->forceFill(['payload' => array_merge($held->payload ?: [], $payload)])->save();

    expect(fn () => app(SupportRefundRequestService::class)->abandonHeldRefund($reviewer, $held->fresh(), 'Closing it.'))
        ->toThrow(ValidationException::class, __('admin.payments.errors.refund_not_abandonable'));

    expect($held->fresh()->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and(RefundRules::allowanceIsSpent($other->fresh()))->toBeTrue()
        ->and(AdminAuditLog::query()->where('action', 'payment.refund_abandoned')->count())->toBe(0);
})->with([
    'reconciled from processing' => [['stale_processing' => ['detected_at' => '2026-10-09T10:00:00+05:00']]],
    'a crashed hand settlement' => [['stale_processing' => ['detected_at' => '2026-10-09T10:00:00+05:00'], 'manual_claim' => ['claimed_at' => '2026-10-09T09:00:00+05:00']]],
]);

it('refuses to abandon a hold whose provider call may have gone through', function (string $reviewReason): void {
    ['reviewer' => $reviewer, 'held' => $held, 'other' => $other] = heldClickRefund();
    $payload = $held->payload ?: [];
    data_set($payload, 'gateway.review_reason', $reviewReason);
    $held->forceFill(['payload' => $payload])->save();

    expect(fn () => app(SupportRefundRequestService::class)->abandonHeldRefund($reviewer, $held->fresh(), 'Closing it.'))
        ->toThrow(ValidationException::class, __('admin.payments.errors.refund_not_abandonable'));

    expect($held->fresh()->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and(RefundRules::allowanceIsSpent($other->fresh()))->toBeTrue();
})->with([
    'the provider timed out' => ['provider_unavailable'],
    'the provider answered something unrecognised' => ['provider_response_unconfirmed'],
    'the gateway threw' => ['gateway_exception'],
    'no recorded reason' => [''],
]);

it('refuses to abandon a refund that is settled or still in flight', function (string $status): void {
    ['reviewer' => $reviewer, 'held' => $held, 'heldOn' => $heldOn] = heldClickRefund();
    $held->forceFill(['status' => $status])->save();

    expect(fn () => app(SupportRefundRequestService::class)->abandonHeldRefund($reviewer, $held->fresh(), 'Closing it.'))
        ->toThrow(ValidationException::class, __('admin.payments.errors.refund_not_abandonable'));

    expect($held->fresh()->status)->toBe($status)
        ->and(AdminAuditLog::query()->where('action', 'payment.refund_abandoned')->count())->toBe(0);
})->with([
    'settled' => [RefundGatewayResult::REFUNDED],
    'in flight' => [RefundGatewayResult::PROCESSING],
    'already abandoned' => [RefundGatewayResult::ABANDONED],
]);

it('requires a reason and the refund permission to abandon a held refund', function (): void {
    ['reviewer' => $reviewer, 'held' => $held] = heldClickRefund();
    $outsider = User::factory()->create();

    expect(fn () => app(SupportRefundRequestService::class)->abandonHeldRefund($reviewer, $held, '  '))
        ->toThrow(ValidationException::class)
        ->and(fn () => app(SupportRefundRequestService::class)->abandonHeldRefund($outsider, $held, 'Closing it.'))
        ->toThrow(AuthorizationException::class);

    expect($held->fresh()->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW);
});

it('offers the abandonment on a held refund in both admin tables and never on a stale one', function (): void {
    ['reviewer' => $reviewer, 'held' => $held, 'heldOn' => $heldOn] = heldClickRefund();
    $this->actingAs($reviewer, 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(ListPayments::class)
        ->assertActionVisible(TestAction::make('abandon_refund')->table($heldOn))
        ->callAction(TestAction::make('abandon_refund')->table($heldOn), ['reason' => 'Duplicate refund raised by mistake.'])
        ->assertHasNoActionErrors();

    expect($held->fresh()->status)->toBe(RefundGatewayResult::ABANDONED);

    ['request' => $request] = RefundRequestTestSupport::pendingRequest();
    $approved = app(SupportRefundRequestService::class)->approve($reviewer, $request, 'Sabab asosli, tasdiqlandi.');

    Livewire::test(ListRefundRequests::class)
        ->assertActionVisible(TestAction::make('abandon_refund')->table($approved))
        ->callAction(TestAction::make('abandon_refund')->table($approved), ['reason' => 'Payer asked to keep the plan.'])
        ->assertHasNoActionErrors();

    expect($approved->refundTransaction->fresh()->status)->toBe(RefundGatewayResult::ABANDONED)
        ->and($request->fresh()->status)->toBe(RefundRequest::STATUS_REJECTED);

    ['payment' => $staleOn] = RefundRequestTestSupport::scenario(providerCode: 'click');
    $stale = app(RefundService::class)->refund($staleOn, 'Will be reconciled.');
    $stale->forceFill(['payload' => array_merge($stale->payload ?: [], ['stale_processing' => ['detected_at' => now()->toIso8601String()]])])->save();

    Livewire::test(ListPayments::class)
        ->assertActionHidden(TestAction::make('abandon_refund')->table($staleOn));
});

it('keeps a hold unabandonable once any attempt may have reached the provider, even after a pre-call retry', function (string $firstAttempt, string $firstReason): void {
    config([
        'edugames.payments.click.refund_url' => 'https://click.test/refund',
        'edugames.payments.click.service_id' => '11',
        'edugames.payments.click.merchant_id' => '22',
        'edugames.payments.click.secret_key' => 'test-secret',
    ]);

    match ($firstAttempt) {
        'unconfirmed' => Http::fake(['click.test/*' => Http::response(['status' => 'pending'], 200)]),
        'timeout' => Http::fake(['click.test/*' => fn () => throw new ConnectionException('timed out')]),
        'exception' => app()->instance(ClickRefundGateway::class, new class extends ClickRefundGateway
        {
            public function refund(Payment $payment, int $amountMinor, string $reason, string $idempotencyKey, ?PaymentTransaction $chargeTransaction = null): RefundGatewayResult
            {
                throw new RuntimeException('connection reset after the request was written');
            }
        }),
    };

    ['reviewer' => $reviewer, 'held' => $held, 'other' => $other] = heldClickRefund();

    expect(data_get($held->payload, 'gateway.review_reason'))->toBe($firstReason);

    app()->forgetInstance(ClickRefundGateway::class);
    Http::fake();
    config(['edugames.payments.click.secret_key' => '']);
    $retried = app(RefundService::class)->retryPending($held->fresh());

    expect($retried->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and(data_get($retried->payload, 'gateway.review_reason'))->toBe('provider_config_missing');
    Http::assertNothingSent();

    expect(fn () => app(SupportRefundRequestService::class)->abandonHeldRefund($reviewer, $retried->fresh(), 'Closing it.'))
        ->toThrow(ValidationException::class, __('admin.payments.errors.refund_not_abandonable'));

    expect($held->fresh()->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and(RefundService::isAbandonable($held->fresh()))->toBeFalse()
        ->and(RefundRules::allowanceIsSpent($other->fresh()))->toBeTrue()
        ->and(AdminAuditLog::query()->where('action', 'payment.refund_abandoned')->count())->toBe(0);
})->with([
    'the provider answered unconfirmed' => ['unconfirmed', 'provider_response_unconfirmed'],
    'the provider timed out' => ['timeout', 'provider_unavailable'],
    'the gateway threw' => ['exception', 'gateway_exception'],
]);

it('requires the same three-character reason to abandon a hold from either table and the service', function (): void {
    ['reviewer' => $reviewer, 'held' => $held, 'heldOn' => $heldOn] = heldClickRefund();

    expect(fn () => app(SupportRefundRequestService::class)->abandonHeldRefund($reviewer, $held, ' ok '))
        ->toThrow(ValidationException::class);

    $this->actingAs($reviewer, 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(ListPayments::class)
        ->callAction(TestAction::make('abandon_refund')->table($heldOn), ['reason' => 'x'])
        ->assertHasActionErrors(['reason' => 'min']);

    expect($held->fresh()->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and(AdminAuditLog::query()->where('action', 'payment.refund_abandoned')->count())->toBe(0);
});
