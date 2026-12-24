<?php

namespace App\Http\Controllers;

use App\Support\HomeCards;
use App\Support\OrganizationSupport;
use App\Support\Pricing\PricingPageCountry;
use App\Support\Pricing\PublicPricingFactsBuilder;
use App\Support\QueryParam;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class HomeController extends Controller
{
    public function __invoke(Request $request, PublicPricingFactsBuilder $pricingFacts, HomeCards $homeCards): View
    {
        $facts = $pricingFacts->build(
            organizationsEnabled: OrganizationSupport::isEnabled(),
            country: PricingPageCountry::resolve($request),
        );
        $activePlanCode = auth()->user()?->loadMissing('activeSubscription.plan')
            ?->activeSubscription
            ?->plan
            ?->code;

        return view('pages.home', [
            'title' => __('navigation.home'),
            'facts' => $facts,
            'activePlanCode' => $activePlanCode,
            'homeCards' => $homeCards->forRequest($request),
            'audience' => $facts->team !== null && QueryParam::string($request, 'for') === 'team' ? 'team' : 'personal',
        ]);
    }
}
