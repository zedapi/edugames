<?php

use App\Enums\PaymentStatus;
use App\Filament\Resources\RefundRequests\Pages\ListRefundRequests;
use App\Models\Notification;
use App\Models\PaymentTransaction;
use App\Services\Billing\RefundService;
use App\Services\Billing\SupportRefundRequestService;
use Database\Seeders\PlansSeeder;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;
use Tests\Feature\Billing\RefundRequestTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed([RolesAndPermissionsSeeder::class, PlansSeeder::class]);
    config([
        'broadcasting.default' => 'null',
        'edugames.payments.click.refund_contract_certified' => true,
        'edugames.payments.click.refund_url' => 'https://click.example.test/refunds',
        'edugames.payments.click.service_id' => 'service-1',
        'edugames.payments.click.merchant_id' => 'merchant-1',
        'edugames.payments.click.secret_key' => 'test-secret',
    ]);
    Storage::fake('local');
    Http::preventStrayRequests();
    $this->reviewer = RefundRequestTestSupport::reviewer();
    $this->actingAs($this->reviewer);
});

function answerRefundsWith(array $body, int $status = 200): void
{
    Http::fake(['https://click.example.test/refunds' => Http::response($body, $status)]);
}

function crashOnce(string $from): Closure
{
    $armed = true;
    PaymentTransaction::updating(function (PaymentTransaction $row) use (&$armed, $from): void {
        if ($armed && $row->getOriginal('status') === $from) {
            throw new RuntimeException('process ended');
        }
    });

    return function () use (&$armed): void {
        $armed = false;
    };
}

it('commits the reserved refund with its request before the gateway is called', function (): void {
    ['request' => $request, 'payment' => $payment] = RefundRequestTestSupport::pendingRequest(providerCode: 'click');
    $baseline = DB::transactionLevel();
    $seen = [];
    Http::fake(['https://click.example.test/refunds' => function () use (&$seen, $request) {
        $refund = PaymentTransaction::query()->where('type', 'refund')->sole();
        $seen[] = [DB::transactionLevel(), $refund->status, (int) $request->fresh()->refund_transaction_id === (int) $refund->getKey()];

        return Http::response(['status' => 'refunded', 'refund_id' => 'click-refund-1']);
    }]);

    $approved = app(SupportRefundRequestService::class)->approve($this->reviewer, $request, 'Sabab asosli.');

    expect($seen)->toBe([[$baseline, 'processing', true]])
        ->and($approved->status)->toBe('refunded')
        ->and($approved->refundTransaction->status)->toBe('refunded')
        ->and($approved->refundTransaction->external_id)->toBe('click-refund-1')
        ->and((int) $approved->refundTransaction->amount_minor)->toBe((int) $payment->amount_minor)
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded);
});

it('keeps a refund an operator can confirm when recording the gateway answer fails', function (): void {
    ['request' => $request, 'payment' => $payment] = RefundRequestTestSupport::pendingRequest(providerCode: 'click');
    answerRefundsWith(['status' => 'refunded', 'refund_id' => 'click-refund-2']);
    $recover = crashOnce('processing');
    $service = app(SupportRefundRequestService::class);

    expect(fn () => $service->approve($this->reviewer, $request, 'Sabab asosli.'))->toThrow(RuntimeException::class);
    $recover();

    $refund = PaymentTransaction::query()->where('type', 'refund')->sole();
    expect($refund->status)->toBe('processing')
        ->and((int) $request->fresh()->refund_transaction_id)->toBe((int) $refund->getKey())
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid);

    $service->processApproved($this->reviewer, $request->fresh());
    Http::assertSentCount(1);

    $this->travel(1)->hours();
    expect(app(RefundService::class)->reconcileStaleProcessing(30))->toBe(1);

    $this->actingAs($this->reviewer, 'admin');
    Filament::setCurrentPanel('admin');
    Livewire::test(ListRefundRequests::class)
        ->assertActionHidden(TestAction::make('reject')->table($request))
        ->assertActionHidden(TestAction::make('prepare_settlement')->table($request))
        ->callAction(TestAction::make('confirm_stale_refund')->table($request), ['provider_refund_id' => 'click-refund-2'])
        ->assertHasNoActionErrors();

    expect($refund->fresh()->status)->toBe('refunded')
        ->and($request->fresh()->status)->toBe('refunded')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded);
    Http::assertSentCount(1);
});

it('sends a reserved refund once when the process ended before the gateway call', function (): void {
    ['request' => $request, 'payment' => $payment] = RefundRequestTestSupport::pendingRequest(providerCode: 'click');
    answerRefundsWith(['status' => 'refunded', 'refund_id' => 'click-refund-3']);
    $recover = crashOnce('pending_manual_review');
    $service = app(SupportRefundRequestService::class);

    expect(fn () => $service->approve($this->reviewer, $request, 'Sabab asosli.'))->toThrow(RuntimeException::class);
    $recover();
    Http::assertNothingSent();

    $refund = PaymentTransaction::query()->where('type', 'refund')->sole();
    expect($refund->status)->toBe('pending_manual_review')
        ->and((int) $request->fresh()->refund_transaction_id)->toBe((int) $refund->getKey())
        ->and(fn () => $service->reject($this->reviewer, $request->fresh(), 'Rad etildi.'))
        ->toThrow(ValidationException::class, __('admin.payments.errors.refund_request_not_pending'));

    $finished = $service->processApproved($this->reviewer, $request->fresh());

    expect($finished->status)->toBe('refunded')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Refunded)
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(1);
    Http::assertSentCount(1);
});

it('never repeats a gateway call whose answer was unclear', function (): void {
    ['request' => $request, 'payment' => $payment] = RefundRequestTestSupport::pendingRequest(providerCode: 'click');
    answerRefundsWith([], 500);
    $service = app(SupportRefundRequestService::class);

    $approved = $service->approve($this->reviewer, $request, 'Sabab asosli.');
    $again = $service->processApproved($this->reviewer, $approved->fresh());

    expect($again->status)->toBe('approved')
        ->and($again->refundTransaction->status)->toBe('pending_manual_review')
        ->and($payment->fresh()->status)->toBe(PaymentStatus::Paid);
    Http::assertSentCount(1);
});

it('reads the answer a parallel operator already got before it sends anything', function (): void {
    ['request' => $request] = RefundRequestTestSupport::pendingRequest(providerCode: 'click');
    config(['edugames.payments.click.refund_contract_certified' => false]);
    $service = app(SupportRefundRequestService::class);
    $seenEarlier = $service->approve($this->reviewer, $request, 'Sabab asosli.');
    config(['edugames.payments.click.refund_contract_certified' => true]);
    answerRefundsWith([], 500);

    $service->processApproved($this->reviewer, $seenEarlier->fresh());
    $service->processApproved($this->reviewer, $seenEarlier);

    Http::assertSentCount(1);
});

it('reserves nothing when the payment changed after the first eligibility check', function (): void {
    ['request' => $request, 'payment' => $payment] = RefundRequestTestSupport::approvedRequestWithoutRefund($this->reviewer);
    $changed = false;
    DB::listen(function ($query) use (&$changed, $payment): void {
        if (! $changed && DB::transactionLevel() > 1 && str_starts_with($query->sql, 'select * from "refund_requests" where "refund_requests"."id" = ?')) {
            $changed = true;
            DB::table('payments')->where('id', $payment->getKey())->update(['status' => 'cancelled']);
        }
    });

    expect(fn () => app(SupportRefundRequestService::class)->processApproved($this->reviewer, $request))
        ->toThrow(ValidationException::class, __('billing.refund_request.errors.not_paid'));

    expect($changed)->toBeTrue()
        ->and($request->fresh()->refund_transaction_id)->toBeNull()
        ->and(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(0);
});

it('does not send an adopted refund whose earlier gateway call had no clear answer', function (): void {
    ['request' => $request, 'payment' => $payment] = RefundRequestTestSupport::pendingRequest(providerCode: 'click');
    $held = PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $payment->provider_id,
        'type' => 'refund',
        'idempotency_key' => 'held-before-request',
        'status' => 'pending_manual_review',
        'amount_minor' => (int) $payment->amount_minor,
        'payload' => ['reason' => 'Direct refund.', 'gateway' => ['review_reason' => 'provider_unavailable']],
    ]);
    answerRefundsWith(['status' => 'refunded', 'refund_id' => 'click-refund-4']);

    $approved = app(SupportRefundRequestService::class)->approve($this->reviewer, $request, 'Sabab asosli.');

    expect((int) $approved->refund_transaction_id)->toBe((int) $held->getKey())
        ->and($held->fresh()->status)->toBe('pending_manual_review');
    Http::assertNothingSent();
});

it('leaves a refund waiting for the provider confirmation unbound', function (): void {
    ['request' => $request, 'payment' => $payment] = RefundRequestTestSupport::pendingRequest(providerCode: 'click');
    PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $payment->provider_id,
        'type' => 'refund',
        'idempotency_key' => 'stale-before-request',
        'status' => 'pending_manual_review',
        'amount_minor' => (int) $payment->amount_minor,
        'payload' => ['reason' => 'Direct refund.', 'stale_processing' => ['detected_at' => now()->toIso8601String()]],
    ]);

    expect(fn () => app(SupportRefundRequestService::class)->approve($this->reviewer, $request, 'Sabab asosli.'))
        ->toThrow(ValidationException::class, __('admin.payments.errors.refund_not_pending_review'));

    expect($request->fresh()->status)->toBe('approved')
        ->and($request->fresh()->refund_transaction_id)->toBeNull()
        ->and(Notification::query()->where('title', __('billing.refund_request.notifications.approved_title', [], $request->user->preferredLocale()))->exists())->toBeFalse();
});

it('refuses to reserve a second refund beside one that is still in progress', function (): void {
    ['request' => $request, 'payment' => $payment] = RefundRequestTestSupport::pendingRequest(providerCode: 'click');
    PaymentTransaction::query()->create([
        'payment_id' => $payment->getKey(),
        'provider_id' => $payment->provider_id,
        'type' => 'refund',
        'idempotency_key' => 'in-progress',
        'status' => 'processing',
        'amount_minor' => (int) $payment->amount_minor,
        'payload' => ['reason' => 'Direct refund.'],
    ]);

    expect(fn () => app(SupportRefundRequestService::class)->approve($this->reviewer, $request, 'Sabab asosli.'))
        ->toThrow(ValidationException::class, __('admin.payments.errors.already_refunded'));

    expect(PaymentTransaction::query()->where('type', 'refund')->count())->toBe(1)
        ->and($request->fresh()->refund_transaction_id)->toBeNull();
    Http::assertNothingSent();
});
