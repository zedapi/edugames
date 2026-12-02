<?php

namespace App\Services\Billing\Refunds;

use App\Models\Payment;
use App\Models\PaymentTransaction;

interface RefundGatewayContract
{
    public function refund(
        Payment $payment,
        int $amountMinor,
        string $reason,
        string $idempotencyKey,
        ?PaymentTransaction $chargeTransaction = null,
    ): RefundGatewayResult;
}
