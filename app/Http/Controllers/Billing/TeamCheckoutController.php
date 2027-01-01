<?php

namespace App\Http\Controllers\Billing;

use App\Exceptions\Organizations\SeatConflictException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Organizations\StoreTeamInvoiceRequest;
use App\Http\Requests\Organizations\StoreTeamPurchaseRequest;
use App\Http\Requests\Organizations\StoreTeamSelectionRequest;
use App\Models\Country;
use App\Models\Organization;
use App\Models\OrganizationBillingProfile;
use App\Models\OrganizationInvoice;
use App\Models\OrganizationSubscription;
use App\Models\Plan;
use App\Models\User;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PublicPricingCatalogService;
use App\Services\Organizations\OrganizationInvoiceAvailability;
use App\Services\Organizations\OrganizationInvoiceService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use App\Services\Organizations\OrganizationService;
use App\Services\Organizations\SchoolToBill;
use App\Services\Organizations\SeatCapacityService;
use App\Support\Localization;
use Closure;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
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
        private readonly OrganizationInvoiceAvailability $invoiceAvailability,
        private readonly SchoolToBill $schools,
        private readonly SeatCapacityService $capacity,
    ) {}

    public function select(StoreTeamSelectionRequest $request): RedirectResponse|JsonResponse
    {
        if ($request->input('channel') === OrganizationQuoteService::CHANNEL_INVOICE && ! $this->invoiceAvailability->isOpen()) {
            return $this->invoiceAvailability->closedResponse($request);
        }

        $plan = $this->requireTeamPlan();
        $quote = $this->quotes->quote($plan, (int) $request->integer('seats'), (string) $request->input('channel', 'card'));

        $request->session()->put(self::SESSION_KEY, [
            'seats' => $quote['seats'],
            'channel' => $quote['channel'],
            'organization' => $request->validated('organization'),
        ]);

        return redirect()->to(Localization::path('/checkout/team').($request->filled('organization') ? '?organization='.$request->validated('organization').'&chosen=1' : ''));
    }

    public function index(Request $request, CheckoutService $checkout): View|RedirectResponse|JsonResponse
    {
        $plan = $this->requireTeamPlan();
        // The billing page names the school and pays for the number planned there, so an older
        // choice made on the pricing page does not follow it, nor one made for another school.
        $selection = (array) $request->session()->get(self::SESSION_KEY, []);
        $sameSchool = ($selection['organization'] ?? null) === $request->input('organization');
        $selection = $sameSchool && (! $request->has('organization') || $request->boolean('chosen')) ? $selection : [];
        $channel = (string) ($selection['channel'] ?? OrganizationQuoteService::CHANNEL_CARD);

        if ($channel === OrganizationQuoteService::CHANNEL_INVOICE && ! $this->invoiceAvailability->isOpen()) {
            $request->session()->forget(self::SESSION_KEY);

            return $this->invoiceAvailability->closedResponse($request);
        }

        // The submit resolves the same school this page does, so a member without
        // billing authority is refused here with the reason. Rendering the plain
        // first-purchase form instead was a dead end: every submit re-resolved their
        // school and answered with an unexplained 403.
        $existing = $this->schools->forPage($request);

        // A renewal takes the number planned for the next period, or what the school already
        // holds: fewer places are planned on the billing page, not picked on the pricing one.
        $licence = $existing?->currentLicence();
        $running = $licence?->isUsable() === true;
        $default = $licence === null ? (int) $plan->seat_min : $this->licences->seatsForNextPeriod($licence, $plan);
        $chosen = (int) ($selection['seats'] ?? $default);
        $seats = max((int) $plan->seat_min, $running ? max($chosen, $default) : $chosen);

        $quote = $this->quotes->quote($plan, $seats, $channel);

        $refusal = $this->licences->purchaseRefusal($existing?->latestLicence(), null, (int) $plan->duration_months, $existing);

        return view('pages.billing.team-checkout', [
            'title' => __('organization.checkout.title'),
            'plan' => $plan,
            'quote' => $quote,
            'channel' => $channel,
            'organization' => $existing,
            'organizationTypes' => (array) config('organizations.types', []),
            'providerOptions' => $checkout->licenceProviderOptions(),
            'defaultProvider' => $checkout->defaultLicenceProvider(),
            'purchaseRefusal' => $refusal?->translatedMessage(),
            'enquiryHelps' => ! in_array($refusal?->reason, [SeatConflictException::PAYMENT_UNDER_REVIEW, SeatConflictException::NEXT_YEAR_PAID], true),
            'nextPeriodStartsAt' => $running ? $licence->current_period_ends_at : null,
            'raisedFrom' => $running && $chosen < $seats ? $chosen : null,
            'referenceCountryIds' => $this->referenceCountryIds(),
        ]);
    }

    public function store(StoreTeamPurchaseRequest $request, CheckoutService $checkout): RedirectResponse|JsonResponse
    {
        $plan = $this->requireTeamPlan();
        $user = $request->user();
        $seats = (int) $request->integer('seats');
        $quote = $this->quotes->quote($plan, $seats, OrganizationQuoteService::CHANNEL_CARD);
        $school = $this->schools->forSubmit($request);
        $this->assertPeriodPurchasable($school, $plan, $seats);

        // A rail refused here leaves nothing behind; refused after the write below it leaves a
        // school and a pending licence with no payment and no reversal.
        $providerCode = $checkout->resolveLicenceProvider((string) $request->input('payment_method'));

        $licence = $this->inSchool(
            $request,
            $user,
            fn (Organization $organization): OrganizationSubscription => $this->licences->createPending($organization, $plan, $quote, OrganizationQuoteService::CHANNEL_CARD),
        );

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
        $target = $url === '' ? Localization::path('/dashboard/organization').'?organization='.$licence->organization?->uuid : $url;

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
        $quote = $this->quotes->quote($plan, $seats, OrganizationQuoteService::CHANNEL_INVOICE);
        $school = $this->schools->forSubmit($request);
        $this->assertPeriodPurchasable($school, $plan, $seats);

        $invoice = $this->inSchool($request, $user, function (Organization $organization) use ($request, $plan, $quote): OrganizationInvoice {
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

        $target = Localization::path('/dashboard/organization/billing').'?organization='.$invoice->organization->uuid;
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
     * The school is locked before its licence. The person is locked only to make a first
     * school once: two first-time purchases would each find none and each create one, and a
     * paid licence would strand on the other. When another page made it meanwhile, the act
     * starts again with that school.
     *
     * @template TWritten of object
     *
     * @param  Closure(Organization): TWritten  $write
     * @return TWritten
     */
    private function inSchool(StoreTeamPurchaseRequest|StoreTeamInvoiceRequest $request, User $user, Closure $write): object
    {
        $school = $this->schools->forSubmit($request);

        if (! $school instanceof Organization) {
            return DB::transaction(function () use ($request, $user, $write): ?object {
                User::query()->whereKey($user->getKey())->lockForUpdate()->firstOrFail();

                return $this->schools->forSubmit($request) instanceof Organization
                    ? null
                    : $write($this->organizations->create($user, $request->validated()));
            }, 3) ?? $this->inSchool($request, $user, $write);
        }

        return DB::transaction(function () use ($request, $school, $user, $write): object {
            [$locked] = $this->capacity->lockSchoolAndLicence((int) $school->getKey());

            // The form renders the school's own details prefilled and editable, so what was
            // changed there is kept.
            return $write($this->organizations->updateProfile($this->schools->authorize($locked), $request->validated(), $user));
        }, 3);
    }

    /**
     * A running licence buys the next period, so what cannot be bought is refused before
     * anything is written or charged.
     */
    private function assertPeriodPurchasable(?Organization $school, Plan $plan, int $seats): void
    {
        $refusal = $this->licences->purchaseRefusal(
            $school?->latestLicence(),
            $seats,
            (int) $plan->duration_months,
            $school,
        );

        if ($refusal !== null) {
            throw ValidationException::withMessages(['seats' => $refusal->translatedMessage()]);
        }
    }
}
