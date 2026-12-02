<?php

use App\Jobs\SendPaymentReceiptEmailJob;
use App\Models\PaymentReceipt;
use App\Services\Billing\PaymentReceiptMailService;
use App\Services\Billing\PaymentReceiptService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Log;
use Tests\Feature\Billing\RefundRequestTestSupport;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(PlansSeeder::class);
});

/**
 * CR-05: every other way this job gives up is logged; a payer gone between the payment
 * and the mail must be too, or a missing receipt leaves no trace. `Log::spy()` records
 * the facade call whatever `LOG_LEVEL` phpunit forces, so this proves the call is made,
 * not that the production sink keeps a `warning`.
 */
it('logs a skipped receipt when the payer is gone instead of returning silently', function (): void {
    ['payment' => $payment, 'user' => $user] = RefundRequestTestSupport::scenario();
    $user->delete();

    Log::spy();

    (new SendPaymentReceiptEmailJob((int) $payment->getKey()))->handle(
        app(PaymentReceiptService::class),
        app(PaymentReceiptMailService::class),
    );

    Log::shouldHaveReceived('warning')
        ->withArgs(fn (string $message, array $context = []): bool => $message === 'billing.receipt.skipped'
            && (int) ($context['payment_id'] ?? 0) === (int) $payment->getKey()
            && ($context['reason'] ?? null) === 'payer_missing')
        ->once();

    expect(PaymentReceipt::query()->where('payment_id', $payment->getKey())->exists())->toBeFalse();
});
