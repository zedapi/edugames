<?php

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Filament\Resources\RefundRequests\Pages\ListRefundRequests;
use App\Models\AdminAuditLog;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\RefundRequest;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Billing\Refunds\RefundEligibility;
use App\Services\Billing\Refunds\RefundGatewayResult;
use App\Services\Billing\RefundService;
use App\Services\Billing\SupportRefundRequestService;
use App\Services\Support\SupportTicketService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Feature\Billing\RefundRequestTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    config()->set('broadcasting.default', 'null');
});

it('refuses a refund decision from a reviewer without the payments permission', function (): void {
    ['request' => $request, 'payment' => $payment, 'subscription' => $subscription] = RefundRequestTestSupport::pendingRequest();
    $outsider = User::factory()->create();

    $this->actingAs($outsider);

    expect(fn () => app(SupportRefundRequestService::class)->approve($outsider, $request, 'Tasdiqlayman.'))
        ->toThrow(AuthorizationException::class)
        ->and(fn () => app(SupportRefundRequestService::class)->reject($outsider, $request, 'Rad etaman.'))
        ->toThrow(AuthorizationException::class);

    expect($request->fresh()->status)->toBe(RefundRequest::STATUS_PENDING)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Active)
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(0);
});

it('refuses a refund decision from a reviewer who cannot answer in the linked ticket', function (): void {
    ['request' => $request, 'payment' => $payment, 'subscription' => $subscription] = RefundRequestTestSupport::pendingRequest();

    $reviewer = User::factory()->create();
    $reviewer->givePermissionTo([
        (string) config('admin.permissions.admin_access'),
        (string) config('admin.permissions.payments_manage'),
    ]);

    expect($reviewer->hasAdminPermission((string) config('admin.permissions.payments_manage')))->toBeTrue()
        ->and($reviewer->hasAdminPermission((string) config('admin.permissions.support_reply')))->toBeFalse();

    $this->actingAs($reviewer);
    $service = app(SupportRefundRequestService::class);
    $refusal = (string) __('admin.refund_requests.errors.support_reply_required');

    // A ValidationException and not an AuthorizationException: the permission check stays
    // behind the refund gate, which an outsider without payments_manage still meets first.
    expect(fn () => $service->approve($reviewer, $request, 'Tasdiqlayman.'))
        ->toThrow(ValidationException::class, $refusal)
        ->and(fn () => $service->reject($reviewer, $request->fresh(), 'Rad etaman.'))
        ->toThrow(ValidationException::class, $refusal);

    $untouched = $request->fresh();

    expect($untouched->status)->toBe(RefundRequest::STATUS_PENDING)
        ->and($untouched->review_reason)->toBeNull()
        ->and($untouched->reviewed_by_id)->toBeNull()
        ->and($untouched->reviewed_at)->toBeNull()
        ->and($untouched->refund_transaction_id)->toBeNull()
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Active)
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(0)
        ->and(AdminAuditLog::query()->whereIn('action', [
            'payment.refund_request_approved',
            'payment.refund_request_rejected',
        ])->count())->toBe(0);

    // The support reply permission is the only thing that refused the decision.
    $reviewer->givePermissionTo((string) config('admin.permissions.support_reply'));

    expect($service->reject($reviewer, $request->fresh(), 'Rad etaman.')->status)
        ->toBe(RefundRequest::STATUS_REJECTED);
});

it('refuses to approve a request that is no longer pending', function (): void {
    ['request' => $request, 'payment' => $payment] = RefundRequestTestSupport::pendingRequest();
    $reviewer = RefundRequestTestSupport::reviewer();

    $this->actingAs($reviewer);
    app(SupportRefundRequestService::class)->reject($reviewer, $request, 'Muddat otib ketgan.');

    expect(fn () => app(SupportRefundRequestService::class)->approve($reviewer, $request->fresh(), 'Fikrimni ozgartirdim.'))
        ->toThrow(ValidationException::class);

    expect($request->fresh()->status)->toBe(RefundRequest::STATUS_REJECTED)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(0);
});

it('holds an approved paynet refund for manual settlement and leaves the payment and subscription live', function (): void {
    ['request' => $request, 'payment' => $payment, 'subscription' => $subscription] = RefundRequestTestSupport::pendingRequest();
    $reviewer = RefundRequestTestSupport::reviewer();
    Http::fake();

    $this->actingAs($reviewer);
    $approved = app(SupportRefundRequestService::class)->approve($reviewer, $request, 'Sabab asosli, tasdiqlandi.');

    $refund = $approved->refundTransaction;

    expect($approved->status)->toBe(RefundRequest::STATUS_APPROVED)
        ->and($approved->approved_at)->not->toBeNull()
        ->and((int) $approved->reviewed_by_id)->toBe((int) $reviewer->getKey())
        ->and($refund)->not->toBeNull()
        ->and($refund->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and((int) $refund->amount_minor)->toBe((int) $payment->amount_minor)
        // The encrypted review reason stays in the request; the transaction carries the
        // reference that points back to it.
        ->and(data_get($refund->payload, 'reason'))->toBe('support-refund-'.$approved->public_id)
        ->and(json_encode($refund->payload))->not->toContain('Sabab asosli')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($payment->fresh()->refunded_at)->toBeNull()
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Active);

    Http::assertNothingSent();
});

// retro-07: the approval announcement is one of two rails and the published refund policy
// states a different settlement for each, so both branches are driven here — the local rail
// must not take the card wording, and the card rail must not ask for bank details.
it('answers an approved refund with the settlement its rail actually performs', function (string $providerCode, string $expected, string $absent): void {
    $reviewer = RefundRequestTestSupport::reviewer();
    ['request' => $request, 'user' => $user, 'payment' => $payment] = RefundRequestTestSupport::pendingRequest(providerCode: $providerCode);
    Http::fake();

    $this->actingAs($reviewer);
    app(SupportRefundRequestService::class)->approve($reviewer, $request, 'Sabab asosli, tasdiqlandi.');

    $locale = $user->preferredLocale();
    $reference = $payment->fresh()->displayReference();
    $message = (string) Notification::query()->latest('id')->firstOrFail()->message;

    expect($message)->toBe(__("billing.refund_request.notifications.{$expected}", ['payment' => $reference], $locale))
        ->and($message)->not->toBe(__("billing.refund_request.notifications.{$absent}", ['payment' => $reference], $locale));
})->with([
    'international card rail returns to the card' => ['lemon_squeezy', 'approved_message_card', 'approved_message'],
    'local rail arranges the transfer in the ticket' => ['paynet', 'approved_message', 'approved_message_card'],
]);

it('refuses to approve a paid payment with nothing left to return, and refuses it at intake too', function (): void {
    ['request' => $request, 'user' => $user, 'payment' => $payment] = RefundRequestTestSupport::pendingRequest(
        paymentOverrides: ['amount_minor' => 0],
    );
    $reviewer = RefundRequestTestSupport::reviewer();
    Http::fake();

    $this->actingAs($reviewer);

    expect(fn () => app(SupportRefundRequestService::class)->approve($reviewer, $request, 'Tasdiqlandi.'))
        ->toThrow(
            ValidationException::class,
            (string) __('billing.refund_request.errors.'.RefundEligibility::CODE_ZERO_AMOUNT),
        );

    $untouched = $request->fresh();

    expect($untouched->status)->toBe(RefundRequest::STATUS_PENDING)
        ->and($untouched->review_reason)->toBeNull()
        ->and($untouched->approved_at)->toBeNull()
        ->and($untouched->refund_transaction_id)->toBeNull()
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(0)
        ->and(AdminAuditLog::query()->where('action', 'payment.refund_request_approved')->count())->toBe(0)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and(app(SupportRefundRequestService::class)->eligibility($user, $payment->fresh())->code)
        ->toBe(RefundEligibility::CODE_ZERO_AMOUNT);

    Http::assertNothingSent();
});

it('rejects an approved request that never obtained a refund transaction and frees the account slot', function (): void {
    $reviewer = RefundRequestTestSupport::reviewer();
    ['request' => $request, 'user' => $user, 'payment' => $payment] = RefundRequestTestSupport::approvedRequestWithoutRefund($reviewer);
    ['payment' => $other] = RefundRequestTestSupport::scenario(user: $user);
    Http::fake();

    $this->actingAs($reviewer);
    $service = app(SupportRefundRequestService::class);

    $rejected = $service->reject($reviewer, $request, 'Tasdiq xato edi, sorov yopildi.');

    expect($rejected->status)->toBe(RefundRequest::STATUS_REJECTED)
        ->and($rejected->review_reason)->toBe('Tasdiq xato edi, sorov yopildi.')
        ->and($rejected->rejected_at)->not->toBeNull()
        ->and($rejected->refund_transaction_id)->toBeNull()
        ->and(DB::table('refund_requests')->where('id', $rejected->getKey())->value('open_user_id'))->toBeNull()
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(0)
        ->and(AdminAuditLog::query()->where('action', 'payment.refund_request_rejected')->count())->toBe(1);

    // The freed slot is the point of the rejection: the payer can file again.
    expect($service->submit($user, $other->public_id, 'Yangi sorov.')->status)
        ->toBe(RefundRequest::STATUS_PENDING);

    // An approved request that did obtain its transaction keeps the refusal.
    ['request' => $settling] = RefundRequestTestSupport::pendingRequest();
    $approved = $service->approve($reviewer, $settling, 'Tasdiqlandi.');

    expect($approved->refund_transaction_id)->not->toBeNull()
        ->and(fn () => $service->reject($reviewer, $approved->fresh(), 'Fikrimni ozgartirdim.'))
        ->toThrow(ValidationException::class, (string) __('admin.payments.errors.refund_request_not_pending'))
        ->and($approved->fresh()->status)->toBe(RefundRequest::STATUS_APPROVED);
});

it('refuses to bind a refund to a request rejected between the approval and the settlement', function (): void {
    $reviewer = RefundRequestTestSupport::reviewer();
    ['request' => $request, 'payment' => $payment] = RefundRequestTestSupport::approvedRequestWithoutRefund($reviewer);
    Http::fake();

    $this->actingAs($reviewer);
    $service = app(SupportRefundRequestService::class);

    // The rejection commits while the settling session still holds an approved copy of
    // the request, which is the interleaving the row lock and the re-read close.
    $service->reject($reviewer, $request->fresh(), 'Tasdiq xato edi, sorov yopildi.');

    expect($request->status)->toBe(RefundRequest::STATUS_APPROVED)
        ->and(fn () => $service->processApproved($reviewer, $request))
        ->toThrow(ValidationException::class, (string) __('admin.payments.errors.refund_request_not_pending'))
        ->and(PaymentTransaction::query()->where('payment_id', $payment->getKey())->where('type', 'refund')->count())->toBe(0)
        ->and($request->fresh()->status)->toBe(RefundRequest::STATUS_REJECTED)
        ->and($request->fresh()->refund_transaction_id)->toBeNull()
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid);

    Http::assertNothingSent();
});

it('leaves an orphaned paynet refund unbound when the request was rejected before the settlement', function (): void {
    $reviewer = RefundRequestTestSupport::reviewer();
    ['request' => $request, 'payment' => $payment, 'provider' => $provider] = RefundRequestTestSupport::approvedRequestWithoutRefund($reviewer);
    Http::fake();

    $orphan = PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'type' => 'refund',
        'status' => RefundGatewayResult::PENDING_MANUAL_REVIEW,
        'amount_minor' => (int) $payment->amount_minor,
        'payload' => ['review_reason' => 'provider_contract_uncertified'],
    ]);

    $this->actingAs($reviewer);
    $service = app(SupportRefundRequestService::class);

    $service->reject($reviewer, $request->fresh(), 'Tasdiq xato edi, sorov yopildi.');

    // Adoption is a write: binding the orphan to a rejected request would reserve the
    // whole amount behind a settlement no action can reach.
    expect(fn () => $service->processApproved($reviewer, $request))
        ->toThrow(ValidationException::class, (string) __('admin.payments.errors.refund_request_not_pending'))
        ->and($request->fresh()->refund_transaction_id)->toBeNull()
        ->and($orphan->fresh()->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and(PaymentTransaction::query()->where('payment_id', $payment->getKey())->where('type', 'refund')->count())->toBe(1)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid);

    Http::assertNothingSent();
});

it('keeps a second approval of the same request to a single refund transaction', function (): void {
    ['request' => $request, 'payment' => $payment, 'subscription' => $subscription] = RefundRequestTestSupport::pendingRequest();
    $reviewer = RefundRequestTestSupport::reviewer();
    Http::fake();

    $this->actingAs($reviewer);
    $service = app(SupportRefundRequestService::class);

    $first = $service->approve($reviewer, $request, 'Tasdiqlandi.');
    $approvedAt = $first->approved_at;
    $second = $service->approve($reviewer, $request->fresh(), 'Tasdiqlandi.');

    expect((int) $second->refund_transaction_id)->toBe((int) $first->refund_transaction_id)
        ->and($second->status)->toBe(RefundRequest::STATUS_APPROVED)
        ->and($second->approved_at->equalTo($approvedAt))->toBeTrue()
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(1)
        ->and($second->refundTransaction->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Active);
});

it('requires a written reason to reject and leaves the payment and subscription untouched', function (): void {
    ['request' => $request, 'payment' => $payment, 'subscription' => $subscription] = RefundRequestTestSupport::pendingRequest();
    $reviewer = RefundRequestTestSupport::reviewer();

    $this->actingAs($reviewer);

    expect(fn () => app(SupportRefundRequestService::class)->reject($reviewer, $request, '  '))
        ->toThrow(ValidationException::class)
        ->and($request->fresh()->status)->toBe(RefundRequest::STATUS_PENDING);

    $rejected = app(SupportRefundRequestService::class)
        ->reject($reviewer, $request->fresh(), 'Muddat otib ketgan, qaytarish mumkin emas.');

    expect($rejected->status)->toBe(RefundRequest::STATUS_REJECTED)
        ->and($rejected->review_reason)->toBe('Muddat otib ketgan, qaytarish mumkin emas.')
        ->and((int) $rejected->reviewed_by_id)->toBe((int) $reviewer->getKey())
        ->and($rejected->reviewed_at)->not->toBeNull()
        ->and($rejected->rejected_at)->not->toBeNull()
        ->and($rejected->approved_at)->toBeNull()
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($payment->fresh()->refunded_at)->toBeNull()
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Active)
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(0);
});

it('refuses manual settlement of a paynet refund with no approved request behind it', function (): void {
    ['payment' => $payment, 'provider' => $provider] = RefundRequestTestSupport::scenario();
    $reviewer = RefundRequestTestSupport::reviewer();

    $refund = PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'type' => 'refund',
        'status' => RefundGatewayResult::PENDING_MANUAL_REVIEW,
        'amount_minor' => (int) $payment->amount_minor,
        'idempotency_key' => 'manual-without-request',
        'payload' => ['reason' => 'Qolda kiritilgan.'],
    ]);

    $this->actingAs($reviewer);

    expect(fn () => app(RefundService::class)->settleManually($refund, 'PAYNET-TRANSFER-1'))
        ->toThrow(ValidationException::class)
        ->and($refund->fresh()->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid);
});

it('refuses manual settlement of a transaction that is not pending manual review', function (): void {
    ['request' => $request, 'payment' => $payment, 'provider' => $provider] = RefundRequestTestSupport::pendingRequest();
    $reviewer = RefundRequestTestSupport::reviewer();

    $refund = PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'type' => 'refund',
        'status' => 'processing',
        'amount_minor' => (int) $payment->amount_minor,
        'idempotency_key' => 'manual-still-processing',
        'payload' => ['reason' => 'Qolda kiritilgan.'],
    ]);
    $request->forceFill([
        'status' => RefundRequest::STATUS_APPROVED,
        'approved_at' => now(),
        'refund_transaction_id' => $refund->getKey(),
    ])->save();

    $this->actingAs($reviewer);

    // `processing` is also what the first operator's claim leaves behind, so this is the
    // refusal a second operator meets while that settlement is still in flight.
    expect(fn () => app(RefundService::class)->settleManually($refund, 'PAYNET-TRANSFER-2'))
        ->toThrow(ValidationException::class, (string) __('admin.payments.errors.refund_not_pending_review'))
        ->and($refund->fresh()->status)->toBe('processing')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid);
});

it('requires an operator reference before recording a manual paynet settlement', function (): void {
    ['request' => $request, 'payment' => $payment] = RefundRequestTestSupport::pendingRequest();
    $reviewer = RefundRequestTestSupport::reviewer();
    Http::fake();

    $this->actingAs($reviewer);
    $refund = app(SupportRefundRequestService::class)
        ->approve($reviewer, $request, 'Tasdiqlandi.')
        ->refundTransaction;

    expect(fn () => app(RefundService::class)->settleManually($refund, '   '))
        ->toThrow(ValidationException::class)
        ->and($refund->fresh()->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid);
});

it('records the manual paynet transfer, refunds the payment and returns the subscription to the free plan', function (): void {
    ['request' => $request, 'payment' => $payment, 'subscription' => $subscription] = RefundRequestTestSupport::pendingRequest();
    $reviewer = RefundRequestTestSupport::reviewer();
    Http::fake();

    $this->actingAs($reviewer);
    $refund = app(SupportRefundRequestService::class)
        ->approve($reviewer, $request, 'Tasdiqlandi.')
        ->refundTransaction;

    $settled = app(RefundService::class)->settleManually($refund, 'PAYNET-TRANSFER-9', 'Kassadan otkazildi.');
    $refundedAt = $payment->fresh()->refunded_at;
    $freePlanId = (int) Plan::query()->where('code', FreeSubscriptionService::PLAN_CODE)->value('id');
    $refundedAudit = AdminAuditLog::query()->where('action', 'payment.refunded')->sole();

    // The reviewer's reason is encrypted on the request; the audit log carries only the
    // reference that leads back to it.
    expect(data_get($refundedAudit->context, 'reason'))->toBe('support-refund-'.$request->fresh()->public_id)
        ->and(json_encode([$refundedAudit->summary, $refundedAudit->before, $refundedAudit->after, $refundedAudit->context]))
        ->not->toContain('Tasdiqlandi');

    expect($settled->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and(data_get($settled->payload, 'gateway.manual'))->toBeTrue()
        ->and(data_get($settled->payload, 'gateway.reference'))->toBe('PAYNET-TRANSFER-9')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and($refundedAt)->not->toBeNull()
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Refunded)
        ->and((int) $subscription->fresh()->plan_id)->toBe($freePlanId)
        ->and($subscription->fresh()->ends_at->isAfter(now()))->toBeFalse();

    $again = app(RefundService::class)->settleManually($settled->fresh(), 'PAYNET-TRANSFER-9');

    expect($again->is($settled))->toBeTrue()
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(1)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and($payment->fresh()->refunded_at->equalTo($refundedAt))->toBeTrue();
});

it('adopts a pending Paynet refund that predates the support path instead of dead-ending it', function (): void {
    ['request' => $request, 'payment' => $payment, 'provider' => $provider] = RefundRequestTestSupport::pendingRequest();

    $orphan = PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $provider->getKey(),
        'type' => 'refund',
        'status' => RefundGatewayResult::PENDING_MANUAL_REVIEW,
        'amount_minor' => (int) $payment->amount_minor,
        'payload' => ['review_reason' => 'provider_contract_uncertified'],
    ]);

    Http::fake();

    $reviewer = RefundRequestTestSupport::reviewer();
    $this->actingAs($reviewer);

    $approved = app(SupportRefundRequestService::class)->approve(
        $reviewer,
        $request,
        'Mijoz haqli, pul qaytariladi.',
    );

    expect((int) $approved->refund_transaction_id)->toBe((int) $orphan->getKey())
        ->and(PaymentTransaction::query()->where('payment_id', $payment->getKey())->where('type', 'refund')->count())->toBe(1)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid);

    $settled = app(RefundService::class)->settleManually($orphan->fresh(), 'BANK-REF-9911');

    expect($settled->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded);
});

it('keeps a request pending when the lifetime allowance is spent between intake and review', function (): void {
    ['request' => $request, 'user' => $user, 'payment' => $payment] = RefundRequestTestSupport::pendingRequest();

    RefundRequestTestSupport::scenario(user: $user, status: PaymentStatus::Refunded->value);

    expect(fn () => app(SupportRefundRequestService::class)->approve(
        RefundRequestTestSupport::reviewer(),
        $request,
        'Tasdiqlanadi.',
    ))->toThrow(ValidationException::class);

    expect($request->fresh()->status)->toBe(RefundRequest::STATUS_PENDING)
        ->and($request->fresh()->refund_transaction_id)->toBeNull()
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid);
});

it('refuses an approve reason longer than the refund reason cap before anything is written', function (): void {
    ['request' => $request, 'payment' => $payment, 'subscription' => $subscription] = RefundRequestTestSupport::pendingRequest();
    $reviewer = RefundRequestTestSupport::reviewer();
    Http::fake();

    $this->actingAs($reviewer);
    $service = app(SupportRefundRequestService::class);

    expect(fn () => $service->approve($reviewer, $request, str_repeat('a', RefundService::REASON_MAX_LENGTH + 1)))
        ->toThrow(ValidationException::class);

    $untouched = $request->fresh();

    expect($untouched->status)->toBe(RefundRequest::STATUS_PENDING)
        ->and($untouched->review_reason)->toBeNull()
        ->and($untouched->reviewed_by_id)->toBeNull()
        ->and($untouched->reviewed_at)->toBeNull()
        ->and($untouched->approved_at)->toBeNull()
        ->and($untouched->refund_transaction_id)->toBeNull()
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(0)
        ->and(AdminAuditLog::query()->where('action', 'payment.refund_request_approved')->count())->toBe(0)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Active);

    // The cap itself still approves, and a rejection keeps its own longer ceiling.
    ['request' => $other] = RefundRequestTestSupport::pendingRequest();
    $approved = $service->approve($reviewer, $other, str_repeat('c', RefundService::REASON_MAX_LENGTH));
    $rejected = $service->reject($reviewer, $request->fresh(), str_repeat('b', 2000));

    expect($approved->status)->toBe(RefundRequest::STATUS_APPROVED)
        ->and(mb_strlen((string) $approved->review_reason))->toBe(RefundService::REASON_MAX_LENGTH)
        ->and($rejected->status)->toBe(RefundRequest::STATUS_REJECTED)
        ->and(mb_strlen((string) $rejected->review_reason))->toBe(2000);
});

it('refuses to approve a stale rejected request while the account holds a newer open one', function (): void {
    ['request' => $stale, 'user' => $user, 'payment' => $payment] = RefundRequestTestSupport::pendingRequest();
    ['payment' => $other] = RefundRequestTestSupport::scenario(user: $user);
    $reviewer = RefundRequestTestSupport::reviewer();
    Http::fake();

    $this->actingAs($reviewer);
    $service = app(SupportRefundRequestService::class);

    // Rejecting the first request frees the account's open slot, so the payer legitimately
    // opens a second one on another payment. Reviving the rejected request then meets the
    // approval re-read with the unique index intact, which is how the state is reached.
    $service->reject($reviewer, $stale, 'Muddat otib ketgan.');
    $reopened = $service->submit($user, $other->public_id, 'Ikkinchi tolov uchun sorov.');

    expect(fn () => $service->approve($reviewer, $stale->fresh(), 'Fikrimni ozgartirdim.'))
        ->toThrow(
            ValidationException::class,
            (string) __('billing.refund_request.errors.'.RefundEligibility::CODE_ALREADY_REQUESTED),
        );

    $refused = $stale->fresh();

    expect($refused->status)->toBe(RefundRequest::STATUS_REJECTED)
        ->and($refused->approved_at)->toBeNull()
        ->and($refused->refund_transaction_id)->toBeNull()
        ->and($reopened->fresh()->status)->toBe(RefundRequest::STATUS_PENDING)
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(0)
        ->and(AdminAuditLog::query()->where('action', 'payment.refund_request_approved')->count())->toBe(0)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($other->fresh()->status)->toBe(PaymentStatus::Paid);

    // Closing the sibling lets the same approval fall through to the status check, so the
    // refusal above is the open-request re-read and not the check that follows it.
    $service->reject($reviewer, $reopened->fresh(), 'Ikkinchi sorov ham yopildi.');

    expect(fn () => $service->approve($reviewer, $stale->fresh(), 'Fikrimni ozgartirdim.'))
        ->toThrow(ValidationException::class, (string) __('admin.payments.errors.refund_request_not_pending'))
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(0);
});

it('drives an approved request that never got a refund transaction to one, and stops at one on a repeat', function (): void {
    $reviewer = RefundRequestTestSupport::reviewer();
    ['request' => $request, 'payment' => $payment, 'subscription' => $subscription] = RefundRequestTestSupport::approvedRequestWithoutRefund($reviewer);
    Http::fake();

    $this->actingAs($reviewer);
    $service = app(SupportRefundRequestService::class);

    expect($request->refund_transaction_id)->toBeNull();

    $prepared = $service->processApproved($reviewer, $request);
    $refund = $prepared->refundTransaction;

    expect($refund)->not->toBeNull()
        ->and($refund->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and((int) $refund->amount_minor)->toBe((int) $payment->amount_minor)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Active);

    $again = $service->processApproved($reviewer, $prepared->fresh());

    expect((int) $again->refund_transaction_id)->toBe((int) $refund->getKey())
        ->and($again->refundTransaction->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(1);

    // The recovered row is a real settlement target, not just a record.
    $settled = app(RefundService::class)->settleManually($refund->fresh(), 'PAYNET-9025555442031056');

    expect($settled->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Refunded);

    Http::assertNothingSent();
});

it('never settles a manual paynet refund twice, whichever stale record the second operator holds', function (): void {
    ['request' => $request, 'payment' => $payment] = RefundRequestTestSupport::pendingRequest();
    $reviewer = RefundRequestTestSupport::reviewer();
    Http::fake();

    $this->actingAs($reviewer);
    $refund = app(SupportRefundRequestService::class)->approve($reviewer, $request, 'Tasdiqlandi.')->refundTransaction;
    $stale = $refund->fresh();

    $settled = app(RefundService::class)->settleManually($refund, 'PAYNET-9025555442031056', 'Birinchi kassir.');
    $refundedAt = $payment->fresh()->refunded_at;

    $this->travelTo(now()->addHour());

    // One operator holds a record taken before the first settlement, the next holds one
    // that already reads refunded. Neither may run finalize() a second time.
    $second = app(RefundService::class)->settleManually($stale, 'PAYNET-9837434223426191', 'Ikkinchi kassir.');
    $third = app(RefundService::class)->settleManually($settled->fresh(), 'PAYNET-9345900523262159');
    $final = $settled->fresh();

    expect((int) $second->getKey())->toBe((int) $settled->getKey())
        ->and((int) $third->getKey())->toBe((int) $settled->getKey())
        ->and($final->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and(data_get($final->payload, 'gateway.reference'))->toBe('PAYNET-9025555442031056')
        ->and(data_get($final->payload, 'gateway.note'))->toBe('Birinchi kassir.')
        ->and($final->external_id)->toBe('manual-'.$final->getKey().'-PAYNET-9025555442031056')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and($payment->fresh()->refunded_at->equalTo($refundedAt))->toBeTrue()
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(1)
        ->and(AdminAuditLog::query()->where('action', 'payment.refunded')->count())->toBe(1)
        ->and(AdminAuditLog::query()->where('action', 'payment.refund_settled_manually')->count())->toBe(1);
});

it('refuses a card number in the operator reference however it is grouped and keeps the reference out of the audit log', function (): void {
    ['request' => $request, 'payment' => $payment] = RefundRequestTestSupport::pendingRequest();
    $reviewer = RefundRequestTestSupport::reviewer();
    Http::fake();

    $this->actingAs($reviewer);
    $refund = app(SupportRefundRequestService::class)->approve($reviewer, $request, 'Tasdiqlandi.')->refundTransaction;
    $service = app(RefundService::class);

    $pans = [
        '4111111111111111',
        '4111 1111 1111 1111',
        '4111-1111-1111-1111',
        '4111.1111.1111.1111',
        // The filter weighs each digit group whole, so a card pasted beside the rest of the
        // operator's note must still be caught by the group it forms.
        'OTKAZMA 4111111111111111 kassadan',
        'Uzcard 8600 1234 5678 9012 raqamiga',
    ];

    foreach ($pans as $pan) {
        expect(fn () => $service->settleManually($refund->fresh(), $pan))
            ->toThrow(ValidationException::class, (string) __('admin.payments.errors.refund_manual_reference_invalid'));
    }

    // The operator note reaches the audit context, so it is filtered the same way.
    expect(fn () => $service->settleManually($refund->fresh(), 'PAYNET-9025555442031056', '4111 1111 1111 1111'))
        ->toThrow(ValidationException::class, (string) __('admin.payments.errors.refund_manual_reference_invalid'))
        ->and($refund->fresh()->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and(AdminAuditLog::query()->where('action', 'payment.refund_settled_manually')->count())->toBe(0);

    // A bank reference whose digit group is card-length but fails Luhn still settles.
    $reference = 'PAYNET-9025555442031056';
    $settled = $service->settleManually($refund->fresh(), $reference);
    $audit = AdminAuditLog::query()->where('action', 'payment.refund_settled_manually')->sole();

    expect($settled->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and(data_get($audit->context, 'reference_sha256'))->toBe(hash('sha256', $reference))
        ->and(json_encode([$audit->summary, $audit->before, $audit->after, $audit->context]))
        ->not->toContain('9025555442031056');
});

it('refuses a card number in the shapes an operator pastes it in', function (string $reference): void {
    ['request' => $request, 'payment' => $payment] = RefundRequestTestSupport::pendingRequest();
    $reviewer = RefundRequestTestSupport::reviewer();
    Http::fake();

    $this->actingAs($reviewer);
    $refund = app(SupportRefundRequestService::class)->approve($reviewer, $request, 'Tasdiqlandi.')->refundTransaction;
    $service = app(RefundService::class);

    expect($service->rejectsManualReference($reference))->toBeTrue();

    expect(fn () => $service->settleManually($refund->fresh(), $reference))
        ->toThrow(ValidationException::class, (string) __('admin.payments.errors.refund_manual_reference_invalid'))
        ->and($refund->fresh()->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid);
})->with([
    'card followed by its CVV' => ['4111 1111 1111 1111 123'],
    'card followed by its expiry' => ['4111111111111111 12/27'],
    'card behind a reference number' => ['REF 20261009 4111111111111111'],
    'slash separators' => ['4111/1111/1111/1111'],
    'underscore separators' => ['4111_1111_1111_1111'],
    'no-break space separators' => ["5555\u{00A0}5555\u{00A0}5555\u{00A0}4444"],
    'fullwidth digits' => ['５５５５５５５５５５５５４４４４'],
    'amex grouped four six five' => ['3782 822463 10005'],
]);

it('settles the operator references a hand transfer actually produces', function (string $reference): void {
    ['request' => $request, 'payment' => $payment] = RefundRequestTestSupport::pendingRequest();
    $reviewer = RefundRequestTestSupport::reviewer();
    Http::fake();

    $this->actingAs($reviewer);
    $refund = app(SupportRefundRequestService::class)->approve($reviewer, $request, 'Tasdiqlandi.')->refundTransaction;

    $settled = app(RefundService::class)->settleManually($refund, $reference);

    expect($settled->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and(data_get($settled->payload, 'gateway.reference'))->toBe($reference)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded);
})->with([
    'sixteen digit transfer id' => 'TXN 2026083112345678',
    'seventeen digit transfer id' => 'OTKAZMA 20260831114500123',
    'date and sequence groups' => 'PAYNET/2026-08-31/00099178341',
    'paynet date whose groups join into a luhn run' => 'PAYNET/2026-04-01/78653761147',
    'date and ten digit transfer id' => '2026-01-21 3257441224',
    'date, time and eight digit transfer id' => '2026-12-03 01:48 51482396',
    'amount and twelve digit transfer id' => '822 000 619245386856',
]);

it('never refuses a generated transfer reference whose long id group is shorter than a card', function (): void {
    $digits = new Random\Randomizer(new Random\Engine\Mt19937(20261009));
    $number = fn (int $length): string => str_pad((string) $digits->getInt(0, 10 ** $length - 1), $length, '0', STR_PAD_LEFT);
    $date = fn (): string => sprintf('2026-%02d-%02d', $digits->getInt(1, 12), $digits->getInt(1, 28));
    $shapes = [
        [2000, fn (): string => 'PAYNET/'.$date().'/'.$number(11)],
        [500, fn (): string => $date().' '.$number(10)],
        [500, fn (): string => $date().sprintf(' %02d:%02d ', $digits->getInt(0, 23), $digits->getInt(0, 59)).$number(8)],
        [500, fn (): string => $digits->getInt(10, 999).' 000 '.$number(12)],
    ];
    $service = app(RefundService::class);
    $refused = [];

    foreach ($shapes as [$samples, $shape]) {
        for ($sample = 0; $sample < $samples; $sample++) {
            $reference = $shape();

            if ($service->rejectsManualReference($reference)) {
                $refused[] = $reference;
            }
        }
    }

    expect($refused)->toBe([]);
});

it('refuses to record a hand transfer over a reconciled refund that carries no operator claim', function (): void {
    ['request' => $request, 'payment' => $payment] = RefundRequestTestSupport::pendingRequest();
    $reviewer = RefundRequestTestSupport::reviewer();
    Http::fake();

    $this->actingAs($reviewer);
    $service = app(SupportRefundRequestService::class);
    $approved = $service->approve($reviewer, $request, 'Tasdiqlandi.');
    $refund = $approved->refundTransaction;

    // A retry that dies between the claim and finalize() is the row whose provider outcome
    // is unknown. Nothing marks it as an operator claim, because none was made.
    $crash = true;
    PaymentTransaction::updating(function (PaymentTransaction $transaction) use (&$crash): void {
        if ($crash && $transaction->getOriginal('status') === 'processing') {
            throw new RuntimeException('crashed between the claim and the local finalize');
        }
    });

    expect(fn () => $service->processApproved($reviewer, $approved->fresh()))->toThrow(RuntimeException::class);

    $crash = false;

    $this->travelTo(now()->addHour());

    expect($refund->fresh()->status)->toBe('processing')
        ->and(app(RefundService::class)->reconcileStaleProcessing(30))->toBe(1);

    $stale = $refund->fresh();

    expect($stale->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and(data_get($stale->payload, 'stale_processing'))->not->toBeNull()
        ->and(data_get($stale->payload, 'manual_claim'))->toBeNull()
        ->and(fn () => app(RefundService::class)->settleManually($stale, 'PAYNET-9025555442031056'))
        ->toThrow(ValidationException::class, (string) __('admin.payments.errors.refund_not_pending_review'))
        ->and($refund->fresh()->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid)
        ->and($payment->fresh()->refunded_at)->toBeNull()
        ->and(AdminAuditLog::query()->where('action', 'payment.refund_settled_manually')->count())->toBe(0);
});

it('records the hand transfer when the reconciled refund carries the operator claim that made no provider call', function (): void {
    ['request' => $request, 'payment' => $payment, 'subscription' => $subscription] = RefundRequestTestSupport::pendingRequest();
    $reviewer = RefundRequestTestSupport::reviewer();
    Http::fake();

    $this->actingAs($reviewer);
    $refund = app(SupportRefundRequestService::class)->approve($reviewer, $request, 'Tasdiqlandi.')->refundTransaction;

    $crash = true;
    PaymentTransaction::updating(function (PaymentTransaction $transaction) use (&$crash): void {
        if ($crash && $transaction->getOriginal('status') === 'processing') {
            throw new RuntimeException('crashed between the claim and the local finalize');
        }
    });

    expect(fn () => app(RefundService::class)->settleManually($refund, 'PAYNET-9025555442031056', 'Birinchi urinish.'))
        ->toThrow(RuntimeException::class);

    $crash = false;
    $claimed = $refund->fresh();

    expect($claimed->status)->toBe('processing')
        ->and((int) data_get($claimed->payload, 'manual_claim.claimed_by'))->toBe((int) $reviewer->getKey())
        ->and(data_get($claimed->payload, 'manual_claim.claimed_at'))->not->toBeNull();

    $this->travelTo(now()->addHour());

    expect(app(RefundService::class)->reconcileStaleProcessing(30))->toBe(1);

    $stale = $refund->fresh();

    expect(data_get($stale->payload, 'stale_processing'))->not->toBeNull()
        ->and(data_get($stale->payload, 'manual_claim'))->not->toBeNull();

    $settled = app(RefundService::class)->settleManually($stale, 'PAYNET-9025555442031056', 'Ikkinchi urinish.');

    expect($settled->status)->toBe(RefundGatewayResult::REFUNDED)
        ->and(data_get($settled->payload, 'gateway.reference'))->toBe('PAYNET-9025555442031056')
        ->and((int) data_get($settled->payload, 'manual_claim.claimed_by'))->toBe((int) $reviewer->getKey())
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and($payment->fresh()->refunded_at)->not->toBeNull()
        ->and($subscription->fresh()->status)->toBe(SubscriptionStatus::Refunded)
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(1);
});

/**
 * CR-07: the approval is told to the payer and posted into the ticket only once the refund
 * is bound. processApproved() can still refuse — two orphaned pending refunds on one payment
 * are ambiguous — and a notice sent before that refusal promises a settlement no action can
 * reach. The panel's own process action binds the refund later and is what announces then.
 */
it('announces an approval only once its refund is bound, on whichever path binds it', function (): void {
    ['request' => $request, 'payment' => $payment, 'provider' => $provider, 'user' => $user] = RefundRequestTestSupport::pendingRequest();
    $reviewer = RefundRequestTestSupport::reviewer();
    Http::fake();

    $ticket = app(SupportTicketService::class)->createTicket($user, [
        'category' => SupportTicket::CATEGORY_REFUND,
        'subject' => 'Refund request',
        'message' => 'Kurs ochilmadi, pulni qaytaring.',
    ], allowSystemCategory: true);
    $request->forceFill(['support_ticket_id' => $ticket->getKey()])->save();

    foreach (['orphan-a', 'orphan-b'] as $key) {
        PaymentTransaction::query()->create([
            'payment_id' => $payment->getKey(),
            'provider_id' => $provider->getKey(),
            'type' => 'refund',
            'idempotency_key' => $key,
            'status' => RefundGatewayResult::PENDING_MANUAL_REVIEW,
            'amount_minor' => (int) $payment->amount_minor,
            'payload' => ['review_reason' => 'provider_contract_uncertified'],
        ]);
    }

    // The staff reply notifies the ticket owner on its own, so only the approval notice
    // is counted: it is the one carrying the approval title.
    $approvedTitle = (string) __('billing.refund_request.notifications.approved_title', [], $user->preferredLocale());
    $approvalNotices = fn (): int => Notification::query()->where('title', $approvedTitle)->count();
    $messagesBefore = SupportMessage::query()->where('ticket_id', $ticket->getKey())->count();

    $this->actingAs($reviewer);
    $service = app(SupportRefundRequestService::class);

    expect(fn () => $service->approve($reviewer, $request->fresh(), 'Tasdiqlandi.'))
        ->toThrow(ValidationException::class, (string) __('admin.payments.errors.refund_orphan_ambiguous'));

    expect($request->fresh()->status)->toBe(RefundRequest::STATUS_APPROVED)
        ->and($request->fresh()->refund_transaction_id)->toBeNull()
        ->and($approvalNotices())->toBe(0)
        ->and(SupportMessage::query()->where('ticket_id', $ticket->getKey())->count())->toBe($messagesBefore);

    // One orphan resolved by hand; the panel's process action binds the other and only
    // now tells the payer, once, in the app and in the ticket.
    PaymentTransaction::query()->where('idempotency_key', 'orphan-b')->delete();

    $processed = $service->processApproved($reviewer, $request->fresh());
    $notice = Notification::query()->where('title', $approvedTitle)->latest('id')->firstOrFail();

    expect($processed->refund_transaction_id)->not->toBeNull()
        ->and($approvalNotices())->toBe(1)
        ->and(NotificationRecipient::query()->where('notification_id', $notice->getKey())->where('user_id', $user->getKey())->exists())->toBeTrue()
        ->and(SupportMessage::query()->where('ticket_id', $ticket->getKey())->count())->toBe($messagesBefore + 1);

    $service->approve($reviewer, $request->fresh(), 'Tasdiqlandi.');
    $service->processApproved($reviewer, $request->fresh());

    expect($approvalNotices())->toBe(1)
        ->and(SupportMessage::query()->where('ticket_id', $ticket->getKey())->count())->toBe($messagesBefore + 1);
});

/**
 * QA-01: the settlement instruction an approval shows the operator is the published refund
 * clause of the rail that returns the money, so it is read off the panel notification the
 * approve action really sends — the key it is chosen by is not the operator-visible channel.
 */
it('shows the operator the settlement instruction of the rail that returns the money', function (string $providerCode, string $expected, string $absent): void {
    ['request' => $request] = RefundRequestTestSupport::pendingRequest(providerCode: $providerCode);
    $reviewer = RefundRequestTestSupport::reviewer();
    Http::fake();

    $this->actingAs($reviewer, 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(ListRefundRequests::class)
        ->callAction(
            TestAction::make('approve')->table($request),
            ['review_reason' => 'Sabab asosli, tasdiqlandi.'],
        )
        ->assertHasNoActionErrors();

    // Since Filament v5.12 the panel notification lives in the mailbox service rather than
    // under a session key of its own, and the component only pulls it on a document GET.
    // This is the same flush-then-pull the component performs.
    $mailbox = app(\Filament\Notifications\NotificationMailbox::class);
    $mailbox->flush();
    $notice = collect($mailbox->tryPull() ?? [])
        ->firstWhere('title', (string) __('admin.refund_requests.approved_title'));

    $approved = $request->fresh();

    expect($approved->status)->toBe(RefundRequest::STATUS_APPROVED)
        // Neither rail settles by itself while its reversal contract is uncertified, so the
        // approval always lands on the instruction branch and never on the settled one.
        ->and($approved->refundTransaction?->status)->toBe(RefundGatewayResult::PENDING_MANUAL_REVIEW)
        ->and($notice)->not->toBeNull()
        ->and(data_get($notice, 'body'))->toBe((string) __($expected))
        ->and(data_get($notice, 'body'))->not->toBe((string) __($absent));
})->with([
    'international card rail returns to the card' => ['lemon_squeezy', 'admin.refund_requests.approved_body_card', 'admin.refund_requests.approved_body'],
    'local rail arranges the transfer by hand' => ['paynet', 'admin.refund_requests.approved_body', 'admin.refund_requests.approved_body_card'],
]);

it('refuses to prepare the settlement of an approved request for a reviewer who cannot answer in the ticket', function (): void {
    $approver = RefundRequestTestSupport::reviewer();
    ['request' => $request, 'payment' => $payment] = RefundRequestTestSupport::approvedRequestWithoutRefund($approver);
    Http::fake();

    $reviewer = User::factory()->create();
    $reviewer->givePermissionTo([
        (string) config('admin.permissions.admin_access'),
        (string) config('admin.permissions.payments_manage'),
    ]);
    $messages = SupportMessage::query()->count();

    $this->actingAs($reviewer);
    $service = app(SupportRefundRequestService::class);

    expect(fn () => $service->processApproved($reviewer, $request))
        ->toThrow(ValidationException::class, (string) __('admin.refund_requests.errors.support_reply_required'));

    expect($request->fresh()->refund_transaction_id)->toBeNull()
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(0)
        ->and(SupportMessage::query()->count())->toBe($messages)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid);

    $this->actingAs($reviewer, 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(ListRefundRequests::class)
        ->assertActionHidden(TestAction::make('prepare_settlement')->table($request));

    $reviewer->givePermissionTo((string) config('admin.permissions.support_reply'));

    expect($service->processApproved($reviewer->fresh(), $request->fresh())->refund_transaction_id)->not->toBeNull();
});
