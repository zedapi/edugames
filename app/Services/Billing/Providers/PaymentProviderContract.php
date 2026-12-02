<?php

namespace App\Services\Billing\Providers;

use App\Models\PaymentIntent;
use App\Services\Billing\CheckoutService;

interface PaymentProviderContract
{
    public function code(): string;

    public function checkout(PaymentIntent $intent, CheckoutService $checkout): array;
}
