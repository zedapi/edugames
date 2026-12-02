<?php

namespace App\Services\Billing\Providers;

use App\Models\PaymentIntent;
use App\Services\Billing\CheckoutService;

class PaynetPaymentProvider implements PaymentProviderContract
{
    public function code(): string
    {
        return 'paynet';
    }

    public function checkout(PaymentIntent $intent, CheckoutService $checkout): array
    {
        return $checkout->paynetCheckout($intent);
    }
}
