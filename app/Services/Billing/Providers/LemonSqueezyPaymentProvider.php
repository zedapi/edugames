<?php

namespace App\Services\Billing\Providers;

use App\Models\PaymentEvent;
use App\Models\PaymentIntent;
use App\Models\PlanProviderPrice;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PaymentEventRecorder;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

class LemonSqueezyPaymentProvider implements PaymentProviderContract
{
    public const CODE = 'lemon_squeezy';

    public function __construct(private readonly LemonSqueezyClient $client) {}

    public function code(): string
    {
        return self::CODE;
    }

    /**
     * @return array{type: string, url: string}
     */
    public function checkout(PaymentIntent $intent, CheckoutService $checkout): array
    {
        $intent->loadMissing(['user', 'plan']);
        $plan = $intent->plan;

        if (! $plan) {
            $this->refuse();
        }

        // The variant id and the markup live in one row, so an absent row refuses the
        // rail instead of charging the domestic price on an international card.
        $price = PlanProviderPrice::forPlan((int) $plan->getKey(), self::CODE);
        $variantId = trim((string) $price?->provider_variant_id);

        if ($variantId === '') {
            $this->refuse();
        }

        // A row carrying one half of the absolute price pair never reaches the provider: it
        // would quote the domestic amount on an international card, or send a soum figure to
        // a dollar store.
        if ($price !== null && (($price->price_minor === null) !== ($price->currency === null))) {
            $this->refuse();
        }

        $storeKey = $checkout->resolvedPrice($plan, self::CODE)['store_key'];
        $client = $this->client->forStore($storeKey);
        $intentCurrency = strtoupper(trim((string) $intent->currency));

        // The store's currency is a display *and* a billing unit: `custom_price` is read in
        // it, so an intent denominated in another currency would charge 4.99 soum for $4.99.
        if ($intentCurrency === '' || $intentCurrency !== $client->storeCurrency()) {
            $this->refuse();
        }

        // That check compares the intent against the *configured* unit, which an operator
        // changing the store's one currency setting at the provider leaves behind: a soum
        // intent would still pass it and send 6 900 000 to a dollar store. The hourly probe
        // is what observes the provider's own value; a contradiction refuses here, and an
        // absent observation does not, so a provider outage still cannot close the rail.
        $contradiction = app(LemonSqueezyStoreCurrencyLedger::class)->contradiction($storeKey);

        if ($contradiction !== null) {
            Log::error('billing.lemon_squeezy.store_currency_mismatch', [
                'store_key' => $storeKey,
                'configured_currency' => $client->storeCurrency(),
                'observed_currency' => $contradiction,
            ]);
            app(PaymentEventRecorder::class)->record(
                PaymentEvent::STORE_CURRENCY_MISMATCH,
                PaymentEvent::SEVERITY_ERROR,
                providerCode: self::CODE,
                intent: $intent,
                context: [
                    'reason' => 'checkout_refused',
                    'store_key' => $storeKey,
                    'configured_currency' => $client->storeCurrency(),
                    'observed_currency' => $contradiction,
                ],
            );

            $this->refuse();
        }

        $customPrice = (int) $intent->amount_minor;
        $minimum = LemonSqueezyStores::minAmountMinor($storeKey, $intentCurrency);

        if ($minimum === null || $customPrice <= 0 || $customPrice < $minimum) {
            $this->refuse();
        }

        $intent = $checkout->rememberProviderBinding($intent, [
            'intent' => (string) $intent->public_id,
            'user' => (string) $intent->user_id,
            'plan' => (string) $plan->code,
            'variant_id' => $variantId,
            'store_key' => $storeKey,
        ]);

        $attributes = [
            'custom_price' => $customPrice,
            // A code entered on the hosted page would lower the charged total below the
            // intent this platform records as paid, so the field is not offered.
            'checkout_options' => [
                'discount' => false,
            ],
            'product_options' => [
                'enabled_variants' => [(int) $variantId],
                'redirect_url' => route('payments.return', [
                    'locale' => app()->getLocale(),
                    'provider' => self::CODE,
                    'intent' => $intent->public_id,
                ]),
            ],
            'checkout_data' => [
                'custom' => [
                    'intent' => (string) $intent->public_id,
                    'user' => (string) $intent->user_id,
                    'plan' => (string) $plan->code,
                ],
            ],
        ];

        if ($intent->expires_at !== null) {
            $attributes['expires_at'] = $intent->expires_at->toIso8601ZuluString();
        }

        $result = $client->createCheckout($attributes, $variantId);

        // The controller hands this address straight to a redirect, so an address outside
        // the provider's own domain is refused rather than followed.
        if (! $result['ok'] || ! $client->isProviderLink($result['url'])) {
            // A store wired with one domain whose provider serves another returns a usable
            // address this platform will not follow: the buyer sees only "unavailable", so
            // the refused host is recorded for whoever has to wire the store.
            if ($result['ok']) {
                $host = strtolower((string) parse_url((string) $result['url'], PHP_URL_HOST));

                Log::error('lemon_squeezy.checkout_link_refused', [
                    'store_key' => $storeKey,
                    'host' => $host,
                ]);
                app(PaymentEventRecorder::class)->record(
                    PaymentEvent::WEBHOOK_REFUSED_LEMON_SQUEEZY,
                    PaymentEvent::SEVERITY_ERROR,
                    providerCode: self::CODE,
                    intent: $intent,
                    context: ['reason' => 'checkout_link_refused', 'store_key' => $storeKey, 'host' => $host],
                );
            }

            $this->refuse();
        }

        return [
            'type' => 'redirect',
            'url' => (string) $result['url'],
        ];
    }

    private function refuse(): never
    {
        throw ValidationException::withMessages([
            'payment_method' => __('billing.errors.provider_not_configured'),
        ]);
    }
}
