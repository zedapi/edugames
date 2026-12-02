<?php

namespace App\Http\Controllers\Organizations;

use App\Http\Controllers\Controller;
use App\Http\Requests\Organizations\StoreOrganizationLeadRequest;
use App\Models\Country;
use App\Services\Organizations\OrganizationLeadService;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class OrganizationLeadController extends Controller
{
    public function __construct(
        private readonly OrganizationLeadService $leads,
    ) {}

    public function create(Request $request): View
    {
        return view('pages.organizations.enquiry', [
            'title' => __('organization.enquiry.title'),
            'organizationTypes' => (array) config('organizations.types', []),
            'countries' => Country::query()->orderBy('name')->get(['id', 'code', 'name']),
            'referenceCountries' => (array) config('organizations.reference_address_countries', []),
        ]);
    }

    public function store(StoreOrganizationLeadRequest $request): RedirectResponse|JsonResponse
    {
        // A filled honeypot answers exactly like a success so a bot learns nothing.
        if (! $request->isHoneypotFilled()) {
            $this->leads->capture($request->validated(), $request->ip());
        }

        if ($request->expectsJson()) {
            return response()->json(['sent' => true]);
        }

        return back()->with('organization_lead_sent', true);
    }
}
