<?php

namespace App\Jobs;

use App\Models\Payment;
use App\Services\Billing\PaymentReceiptMailService;
use App\Services\Billing\PaymentReceiptService;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUnique;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;
use RuntimeException;

class SendPaymentReceiptEmailJob implements ShouldBeUnique, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 3;

    public int $uniqueFor = 3600;

    // Bound the mail round-trip so a hung SMTP/API conversation cannot outlive
    // the queue retry_after window (90s) and get re-reserved into a duplicate
    // receipt send. Backoff spaces out retries on transient provider errors.
    public int $timeout = 60;

    /** @var array<int, int> */
    public array $backoff = [10, 30, 60];

    public function __construct(
        public readonly int $paymentId,
    ) {}

    public function uniqueId(): string
    {
        return 'payment-receipt-mail:'.$this->paymentId;
    }

    public function handle(
        PaymentReceiptService $receipts,
        PaymentReceiptMailService $mailer,
    ): void {
        $payment = Payment::query()
            ->with(['user.activeSubscription', 'plan', 'provider', 'intent'])
            ->find($this->paymentId);

        if (! $payment || $payment->isEnteredByHand()) {
            return;
        }

        // A soft-deleted payer resolves the relation to null, and every step below reads it.
        if (! $payment->user) {
            Log::warning('billing.receipt.skipped', [
                'payment_id' => $payment->getKey(),
                'reason' => 'payer_missing',
            ]);

            return;
        }

        $receipt = $receipts->generate($payment);

        if (! $mailer->send($payment, $receipt)) {
            throw new RuntimeException('payment_receipt_mail_delivery_failed');
        }
    }
}
