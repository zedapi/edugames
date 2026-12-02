<?php

namespace App\Support\Pricing;

use App\Support\RequestCountry;
use Illuminate\Http\Request;

final class PricingPageCountry
{
    /**
     * Null while the switch is off, so the resolver is never consulted.
     */
    public static function resolve(Request $request): ?string
    {
        if (! (bool) config('edugames.payments.defaults.country_priced_pricing_page_enabled', false)) {
            return null;
        }

        return app(RequestCountry::class)->forRequest($request);
    }
}
