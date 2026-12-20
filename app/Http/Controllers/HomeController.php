<?php

namespace App\Http\Controllers;

use App\Services\Games\HomeSubjectDiscovery;
use App\Support\OrganizationSupport;
use App\Support\Pricing\PricingPageCountry;
use App\Support\Pricing\PublicPricingFactsBuilder;
use App\Support\QueryParam;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;

class HomeController extends Controller
{
    public function __invoke(
        Request $request,
        PublicPricingFactsBuilder $pricingFacts,
        HomeSubjectDiscovery $discovery,
    ): View {
        $facts = $pricingFacts->build(
            organizationsEnabled: OrganizationSupport::isEnabled(),
            country: PricingPageCountry::resolve($request),
        );
        $activePlanCode = auth()->user()?->loadMissing('activeSubscription.plan')
            ?->activeSubscription
            ?->plan
            ?->code;

        $locale = app()->getLocale();
        $subjects = $discovery->subjects($locale);
        $selectedSubjectId = QueryParam::int($request, 'subject');
        $selectedSubject = collect($subjects)
            ->firstWhere('id', $selectedSubjectId);

        return view('pages.home', [
            'title' => __('navigation.home'),
            'subjects' => $subjects,
            'selectedSubject' => $selectedSubject,
            'subjectSets' => $discovery->sets($selectedSubject['id'] ?? null, $locale),
            'heroDemo' => $discovery->featuredDemo($selectedSubject['id'] ?? null, $locale),
            'facts' => $facts,
            'activePlanCode' => $activePlanCode,
            'audience' => $facts->team !== null && QueryParam::string($request, 'for') === 'team' ? 'team' : 'personal',
        ]);
    }
}
