<?php

namespace App\Http\Controllers;

use App\Http\Middleware\RecordVisitorAnalytics;
use App\Services\Analytics\DailyAnalyticsService;
use App\Support\OrganizationSupport;
use App\Support\Pricing\PricingPageCountry;
use App\Support\Pricing\PublicPricingFactsBuilder;
use App\Support\QueryParam;
use Illuminate\Contracts\View\View;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

class PricingController extends Controller
{
    /**
     * The builder is resolved per call, not held on the controller: the router caches the
     * controller instance for the container's lifetime, and the checkout service the builder
     * consults memoizes provider availability per instance.
     */
    public function index(
        Request $request,
        PublicPricingFactsBuilder $pricingFacts,
        DailyAnalyticsService $analytics,
    ): View|Response {
        if (! RecordVisitorAnalytics::isBotAgent($request->userAgent())) {
            $analytics->recordUserEvent(DailyAnalyticsService::EVENT_PRICING_VIEWED, $request->user());
        }

        $facts = $pricingFacts->build(
            organizationsEnabled: OrganizationSupport::isEnabled(),
            country: PricingPageCountry::resolve($request),
        );

        $user = auth()->user();
        $activePlanCode = $user?->loadMissing('activeSubscription.plan')
            ?->activeSubscription
            ?->plan
            ?->code;

        // The dialog's body is fetched from checkout.panel when it opens, so this page carries
        // the pay action and nothing of the buyer's quote.
        $checkoutModal = $user !== null && $facts->paidPlans() !== [];
        $requestedPlan = QueryParam::string($request, 'plan');
        $plan = $requestedPlan !== '' ? $requestedPlan : (string) $request->session()->get('billing.selected_plan_code');

        $view = view('pages.pricing.index', [
            'title' => __('pricing.title'),
            'facts' => $facts,
            'activePlanCode' => $activePlanCode,
            'audience' => $facts->team !== null && QueryParam::string($request, 'for') === 'team' ? 'team' : 'personal',
            'checkoutModal' => $checkoutModal,
            'checkoutPlanCode' => $plan === '' ? null : strtolower(trim($plan)),
            // The retired checkout path, the sign-in that carried a plan and a provider's return
            // all land here asking for the dialog itself.
            'checkoutAutoOpen' => $checkoutModal && QueryParam::string($request, 'checkout') === 'open',
        ]);

        if (! $checkoutModal) {
            return $view;
        }

        // The page still names this buyer's active plan and carries the CSRF token its pay
        // action posts with, so no shared cache may hold it.
        return response($view)->header('Cache-Control', 'private, no-store, max-age=0');
    }
}
