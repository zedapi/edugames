<?php

namespace App\Support\Billing;

final class CheckoutQuotePayload
{
    /**
     * The one shape the checkout UI reads a server quote in. Minor units only: the single
     * client formatter divides, so a pre-divided value here would be a second conversion of
     * the same amount.
     *
     * @param  array<string, mixed>  $quote
     * @return array<string, mixed>
     */
    public static function fromQuote(array $quote, string $planCode): array
    {
        return [
            // The selection this quote answers for. The block renders only while it matches
            // what the buyer currently has selected, so a stale quote can never put a
            // campaign price over another plan or another rail.
            'key' => $planCode.'|'.(string) ($quote['provider_code'] ?? ''),
            'plan_code' => $planCode,
            'provider_code' => (string) ($quote['provider_code'] ?? ''),
            'base_amount_minor' => (int) $quote['base_amount_minor'],
            'amount_before_minor' => (int) $quote['amount_before_minor'],
            'provider_markup_amount_minor' => (int) $quote['provider_markup_amount_minor'],
            'campaign_discount_minor' => (int) ($quote['campaign_discount_minor'] ?? 0),
            'campaign_percent' => (int) ($quote['campaign_percent'] ?? 0),
            'campaign_price_minor' => (int) ($quote['campaign_price_minor'] ?? $quote['amount_before_minor']),
            'campaign_hold_expires_at' => $quote['campaign_hold_expires_at'] ?? null,
            'campaign_lapsed' => (bool) ($quote['campaign_lapsed'] ?? false),
            'discount_amount_minor' => (int) $quote['discount_amount_minor'],
            'proration_credit_minor' => (int) $quote['proration_credit_minor'],
            'amount_after_minor' => (int) $quote['amount_after_minor'],
            'promo_code' => $quote['promo_code'],
            'change_type' => (string) $quote['change_type'],
            // Without the currency the recomputed total renders under whichever label the
            // page last had, which is the wrong one the moment a rail prices in dollars.
            'currency' => (string) $quote['currency'],
        ];
    }
}
