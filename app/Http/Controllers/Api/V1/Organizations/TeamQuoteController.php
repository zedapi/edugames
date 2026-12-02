<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Http\Controllers\Controller;
use App\Models\Plan;
use App\Services\Billing\PublicPricingCatalogService;
use App\Services\Organizations\OrganizationQuoteService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;

class TeamQuoteController extends Controller
{
    public function __construct(
        private readonly PublicPricingCatalogService $catalog,
        private readonly OrganizationQuoteService $quotes,
    ) {}

    /**
     * Public stepper price. Gross figures only: net and VAT belong on invoices and
     * receipts, never on an unauthenticated endpoint.
     */
    public function __invoke(Request $request): JsonResponse
    {
        $plan = $this->catalog->teamPlan();

        if (! $plan instanceof Plan) {
            return ApiResponse::error('team_plan_unavailable', 'organization.errors.plan_not_available', 404);
        }

        $quote = $this->quotes->quote($plan, (int) $request->integer('seats'), 'card');

        return ApiResponse::success('team_quote', 'organization.quote_ready', [
            'plan_code' => $quote['plan_code'],
            'seats' => $quote['seats'],
            'unit_price_minor' => $quote['unit_price_minor'],
            'list_unit_price_minor' => $quote['list_unit_price_minor'],
            'discount_percent' => $quote['discount_percent'],
            'total_gross_minor' => $quote['total_gross_minor'],
            'currency' => $quote['currency'],
            'seat_min' => (int) $plan->seat_min,
            'seat_max' => $this->quotes->maxOnlineSeats($plan),
        ]);
    }
}
