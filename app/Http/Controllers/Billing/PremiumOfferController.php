<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\PremiumOffer;
use App\Services\Billing\PremiumOfferService;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PremiumOfferController extends Controller
{
    /**
     * Idempotent on purpose: a second dismissal of the same offer is the buyer's browser
     * retrying, not an error, and a dismissal that never arrives must leave the offer open
     * rather than cost its holder a stage.
     */
    public function dismiss(Request $request, string $locale, PremiumOfferService $offers): Response
    {
        $validated = $request->validate([
            'offer' => ['required', 'string', 'size:24', 'regex:/^[a-f0-9]+$/'],
        ]);

        $offer = PremiumOffer::query()
            ->where('public_id', $validated['offer'])
            ->where('user_id', $request->user()->getKey())
            ->first();

        if ($offer instanceof PremiumOffer) {
            $offers->dismiss($offer);
        }

        return response()->noContent();
    }
}
