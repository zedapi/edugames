<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Http\Requests\Organizations\StoreTeamInvoiceRequest;
use App\Http\Requests\Organizations\StoreTeamPurchaseRequest;
use App\Http\Requests\Organizations\StoreTeamSelectionRequest;
use App\Models\Country;
use App\Models\Organization;
use App\Models\OrganizationBillingProfile;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationMember;
use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PublicPricingCatalogService;
use App\Services\Organizations\OrganizationInvoiceService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use App\Services\Organizations\OrganizationService;
use App\Support\Localization;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class TeamCheckoutController extends Controller
{
    private const SESSION_KEY = 'team_checkout';

    public function __construct(
        private readonly PublicPricingCatalogService $catalog,
        private readonly OrganizationQuoteService $quotes,
        private readonly OrganizationService $organizations,
        private readonly OrganizationLicenceService $licences,
        private readonly OrganizationInvoiceService $invoices,
    ) {}

    public function select(StoreTeamSelectionRequest $request): RedirectResponse
    {
        $plan = $this->requireTeamPlan();
        $quote = $this->quotes->quote($plan, (int) $request->integer('seats'), (string) $request->input('channel', 'card'));

        $request->session()->put(self::SESSION_KEY, [
            'seats' => $quote['seats'],
            'channel' => $quote['channel'],
        ]);

        return redirect()->to(Localization::path('/checkout/team'));
    }

    public function index(Request $request, CheckoutService $checkout): View
    {
        $plan = $this->requireTeamPlan();
        $selection = (array) $request->session()->get(self::SESSION_KEY, []);
        $channel = (string) ($selection['channel'] ?? OrganizationQuoteService::CHANNEL_CARD);
        // The submit resolves the same school this page does, so a member without
        // billing authority is refused here with the reason. Rendering the plain
        // first-purchase form instead was a dead end: every submit re-resolved their
        // school and answered with an unexplained 403.
        $this->assertMayBillOwnedOrganization($request);

        $existing = $this->authorizedOrganization($request);

        // A renewal defaults to what the school already holds. Seeding `seat_min`
        // instead turned the default submit into `deferReduction()`, which saves
        // seats_next, takes no payment and never renews.
        $licence = $existing?->currentLicence();
        $default = $licence === null
            ? (int) $plan->seat_min
            : (int) ($licence->seats_next ?? $licence->seats_paid);

        $seats = max((int) $plan->seat_min, (int) ($selection['seats'] ?? $default));

        $quote = $this->quotes->quote($plan, $seats, $channel);

        return view('pages.billing.team-checkout', [
            'title' => __('organization.checkout.title'),
            'plan' => $plan,
            'quote' => $quote,
            'channel' => $channel,
            'organization' => $existing,
            'organizationTypes' => (array) config('organizations.types', []),
            'providerOptions' => $checkout->oneTimeProviderOptions(),
            'defaultProvider' => $checkout->defaultProvider(null),
            'referenceCountryIds' => $this->referenceCountryIds(),
        ]);
    }

    public function store(StoreTeamPurchaseRequest $request, CheckoutService $checkout): RedirectResponse|JsonResponse
    {
        $plan = $this->requireTeamPlan();
        $user = $request->user();
        $seats = (int) $request->integer('seats');

        if (($deferred = $this->deferReduction($request, $seats)) !== null) {
            return $deferred;
        }

        $quote = $this->quotes->quote($plan, $seats, OrganizationQuoteService::CHANNEL_CARD);

        // A rail refused here leaves nothing behind; refused after the write below it leaves a
        // school and a pending licence with no payment and no reversal.
        $providerCode = $checkout->resolveLicenceProvider((string) $request->input('payment_method'));

        $licence = DB::transaction(function () use ($request, $user, $plan, $quote) {
            $organization = $this->resolveOrCreateOrganization($request, $user, $request->validated());

            return $this->licences->createPending($organization, $plan, $quote, OrganizationQuoteService::CHANNEL_CARD);
        });

        $result = $checkout->createOrganizationIntent(
            $user,
            $licence,
            $plan,
            $quote,
            $providerCode,
            $request->ip(),
        );

        $request->session()->forget(self::SESSION_KEY);

        $url = (string) ($result['checkout']['url'] ?? '');
        $target = $url === '' ? Localization::path('/dashboard/organization') : $url;

        if ($request->expectsJson()) {
            return response()->json(['redirect' => $target]);
        }

        return $url === '' ? redirect()->to($target) : redirect()->away($target);
    }

    public function storeInvoice(StoreTeamInvoiceRequest $request): RedirectResponse|JsonResponse
    {
        $plan = $this->requireTeamPlan();
        $user = $request->user();
        $seats = (int) $request->integer('seats');

        if (($deferred = $this->deferReduction($request, $seats)) !== null) {
            return $deferred;
        }

        $quote = $this->quotes->quote($plan, $seats, OrganizationQuoteService::CHANNEL_INVOICE);

        $invoice = DB::transaction(function () use ($request, $user, $plan, $quote) {
            $organization = $this->resolveOrCreateOrganization($request, $user, $request->validated());

            OrganizationBillingProfile::query()->updateOrCreate(
                ['organization_id' => $organization->getKey()],
                [
                    'legal_name' => $request->string('legal_name')->trim()->value(),
                    'tin' => $request->string('tin')->trim()->value(),
                    'oked' => $request->filled('oked') ? $request->string('oked')->trim()->value() : null,
                    'vat_registered' => $request->boolean('vat_registered'),
                    'vat_code' => $request->filled('vat_code') ? $request->string('vat_code')->trim()->value() : null,
                    'bank_name' => $request->string('bank_name')->trim()->value(),
                    'bank_mfo' => $request->string('bank_mfo')->trim()->value(),
                    'bank_account' => $request->string('bank_account')->trim()->value(),
                    'legal_address' => $request->string('legal_address')->trim()->value(),
                    'director_name' => $request->string('director_name')->trim()->value(),
                    'contact_phone' => $request->string('billing_phone')->trim()->value(),
                    'contact_email' => $request->string('billing_email')->trim()->value(),
                ],
            );

            $licence = $this->licences->createPending(
                $organization,
                $plan,
                $quote,
                OrganizationQuoteService::CHANNEL_INVOICE,
            );

            // A live licence keeps its paid figures: an unpaid invoice must never move
            // seats_paid on seats the school is already using. It is quoted as a
            // renewal and only the confirmed transfer changes the licence.
            return $this->invoices->issue(
                $organization,
                $licence,
                $quote,
                $licence->grantsAccess() ? OrganizationInvoice::KIND_RENEWAL : OrganizationInvoice::KIND_NEW,
            );
        });

        $request->session()->forget(self::SESSION_KEY);

        $target = Localization::path('/dashboard/organization/billing');
        $status = __('organization.flash.invoice_issued', ['number' => $invoice->number]);

        if ($request->expectsJson()) {
            $request->session()->flash('status', $status);

            return response()->json(['redirect' => $target]);
        }

        return redirect()->to($target)->with('status', $status);
    }

    /**
     * The form switches between cascading selects and free text on the country, so it
     * needs the ids the reference data actually covers.
     *
     * @return array<int, int>
     */
    private function referenceCountryIds(): array
    {
        $codes = array_map('strtoupper', (array) config('organizations.reference_address_countries', []));

        return Country::query()
            ->whereIn('code', $codes)
            ->pluck('id')
            ->map(fn ($id): int => (int) $id)
            ->all();
    }

    private function requireTeamPlan(): Plan
    {
        $plan = $this->catalog->teamPlan();

        if (! $plan instanceof Plan) {
            throw ValidationException::withMessages([
                'plan' => __('organization.errors.plan_not_available'),
            ]);
        }

        return $plan;
    }

    /**
     * The one selector the console renders and mutates through. There is deliberately
     * no `owner_user_id` fallback: it ordered newest-first against the console's
     * manager-first order, so the money path could transact against a school the
     * console refuses to render.
     */
    private function ownedOrganization(Request $request): ?Organization
    {
        $member = OrganizationMember::query()
            ->with('organization')
            ->forConsole($request->user()?->getKey())
            ->first();

        return $member?->organization instanceof Organization ? $member->organization : null;
    }

    /**
     * Billing authority, not membership: a seat-holding teacher resolves the same
     * school as its owner, and without this could rewrite its bank requisites, issue
     * an invoice in its name and cut its next-period seats.
     */
    private function authorizedOrganization(Request $request): ?Organization
    {
        $organization = $this->ownedOrganization($request);

        if (! $organization instanceof Organization) {
            return null;
        }

        return Gate::allows('manageBilling', $organization) ? $organization : null;
    }

    /**
     * One refusal for the whole flow, with the reason the generic gate cannot give:
     * a suspended school and a seat-holding teacher fail the same ability for very
     * different reasons.
     */
    private function assertMayBillOwnedOrganization(Request $request): ?Organization
    {
        $organization = $this->ownedOrganization($request);

        if (! $organization instanceof Organization || Gate::allows('manageBilling', $organization)) {
            return $organization;
        }

        abort(403, $organization->isSuspended()
            ? __('organization.errors.organization_suspended')
            : __('organization.errors.billing_not_allowed'));
    }

    /**
     * Resolve-and-create is one critical section per user: two concurrent first-time
     * checkouts would each find nothing and each create a school, and the console
     * renders only the lowest-id one, so a paid licence strands on the other.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function resolveOrCreateOrganization(Request $request, User $user, array $attributes): Organization
    {
        User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

        $organization = $this->assertMayBillOwnedOrganization($request);

        if ($organization instanceof Organization) {
            // The form renders these fields prefilled and editable, and the billing
            // profile from the same submit is persisted; dropping the school's own
            // details silently is the inconsistency.
            return $this->organizations->updateProfile($organization, $attributes, $user);
        }

        return $this->organizations->create($user, $attributes);
    }

    /**
     * A live licence cannot shrink mid-period: `renew()` clamps the capacity up, so
     * charging the smaller figure would hand the school the larger one for a full new
     * period at the lower price. The reduction is recorded for the period boundary and
     * no payment is taken.
     */
    private function deferReduction(Request $request, int $seats): RedirectResponse|JsonResponse|null
    {
        // Cutting next period's seats is a billing mutation, so it is gated like one.
        $licence = $this->authorizedOrganization($request)?->currentLicence();

        if ($licence === null || ! $licence->isUsable() || $seats >= (int) $licence->seats_paid) {
            return null;
        }

        // The reduction the school already recorded is not deferred a second time: the
        // form defaults to that figure, so re-saving it took no payment and redirected
        // back to the same default, and the renewal could never be bought. `renew()`
        // applies exactly this figure. A count that has since fallen below the seats in
        // use is re-clamped by `setSeatsNext()` and offered again on the next default.
        if ($seats === (int) $licence->seats_next && $seats >= (int) $licence->seats_used) {
            return null;
        }

        $saved = $this->licences->setSeatsNext($licence, $seats);
        $request->session()->forget(self::SESSION_KEY);

        $status = __('organization.flash.seats_next_saved', [
            'seats' => (int) $saved->seats_next,
            'date' => $saved->current_period_ends_at?->format('d.m.Y') ?: '—',
        ]);
        $target = Localization::path('/dashboard/organization/billing');

        // Null is the callers' "not deferred, go on and charge" signal, so the JSON
        // branch must answer with its own response: the browser submits by XHR, and
        // returning null here saved seats_next and still took the smaller payment
        // while renew() clamped the capacity back up.
        if ($request->expectsJson()) {
            $request->session()->flash('status', $status);

            return response()->json(['redirect' => $target]);
        }

        return redirect()->to($target)->with('status', $status);
    }
}
