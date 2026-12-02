<?php

namespace App\Services\Billing\Providers;

use App\Models\PaymentIntent;
use App\Services\Billing\CheckoutService;

class ClickPaymentProvider implements PaymentProviderContract
{
    public function __construct(private readonly bool $cardWidget = false) {}

    public function code(): string
    {
        return $this->cardWidget ? 'click_card' : 'click';
    }

    public function checkout(PaymentIntent $intent, CheckoutService $checkout): array
    {
        return $checkout->clickCheckout($intent, $this->cardWidget);
    }
}
