<?php

namespace App\Http\Controllers\Organizations;

use App\Enums\SeatStatus;
use App\Http\Controllers\Controller;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\OrganizationJoinRequest;
use App\Models\OrganizationLicenceEntry;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\PaymentIntent;
use App\Services\Billing\CheckoutService;
use App\Services\Billing\PublicPricingCatalogService;
use App\Services\Organizations\OrganizationInvoiceAvailability;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use App\Services\Organizations\OrganizationUsageService;
use App\Services\Organizations\SchoolToBill;
use App\Services\Organizations\SeatCapacityService;
use Illuminate\Contracts\View\View;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Gate;
use Symfony\Component\HttpFoundation\StreamedResponse;

class OrganizationDashboardController extends Controller
{
    private const MEMBERS_PER_PAGE = 25;

    private const INVOICES_PER_PAGE = 12;

    public function __construct(
        private readonly OrganizationUsageService $usage,
        private readonly OrganizationQuoteService $quotes,
        private readonly OrganizationLicenceService $licences,
        private readonly SeatCapacityService $capacity,
        private readonly SchoolToBill $schools,
    ) {}

    public function overview(Request $request): View
    {
        [$organization, $member, $licence] = $this->context($request);
        $canManage = $member->managesOrganization();

        return view('pages.dashboard.organization.overview', [
            'title' => __('organization.console.overview.title'),
            'organization' => $organization,
            'member' => $member,
            'licence' => $licence,
            'canManage' => $canManage,
            'seatSummary' => $this->seatSummary($licence),
            'nextTerm' => $licence === null ? null : $this->licences->terms($licence)['next'],
            'renewalAwaitsReview' => $canManage && $this->renewalAwaitsReview($organization, $licence),
            'orderOpen' => $licence === null && Gate::allows('manageBilling', $organization) && $this->openOrders($organization)->exists(),
            'ownOrderOpen' => $licence === null && $this->ownOrderOpen($organization, $member),
            'licenceEndedOn' => $licence === null ? $this->licenceEndedOn($organization) : null,
            'recentAudit' => $canManage
                ? $organization->auditLogs()->with('actor:id,name')->limit(10)->get()
                : collect(),
        ]);
    }

    public function members(Request $request): View
    {
        [$organization, $member, $licence] = $this->managed($request);
        $licenceRuns = $licence !== null;

        return view('pages.dashboard.organization.members', [
            'title' => __('organization.console.members.title'),
            'organization' => $organization,
            'member' => $member,
            'licence' => $licence,
            'canManage' => true,
            'licenceRuns' => $licenceRuns,
            'renewalAwaitsReview' => ! $licenceRuns && $this->renewalAwaitsReview($organization, $licence),
            'orderOpen' => ! $licenceRuns && $this->openOrders($organization)->exists(),
            'ownOrderOpen' => ! $licenceRuns && $this->ownOrderOpen($organization, $member),
            'licenceEndedOn' => $licenceRuns ? null : $this->licenceEndedOn($organization),
            'seatSummary' => $this->seatSummary($licence),
            'members' => OrganizationMember::query()
                ->with(['user:id,name,email,is_verified,last_login_at'])
                ->where('organization_id', $organization->getKey())
                ->orderByRaw("CASE WHEN seat_status = '".SeatStatus::Removed->value."' THEN 1 ELSE 0 END")
                ->orderBy('id')
                ->paginate(self::MEMBERS_PER_PAGE)
                ->withQueryString(),
            'pendingInvites' => OrganizationInvite::query()
                ->where('organization_id', $organization->getKey())
                ->where('status', OrganizationInvite::STATUS_PENDING)
                ->orderByDesc('id')
                ->get(),
            'joinRequests' => OrganizationJoinRequest::query()
                ->with('user:id,name,email,is_verified')
                ->where('organization_id', $organization->getKey())
                ->where('status', OrganizationJoinRequest::STATUS_PENDING)
                ->orderBy('id')
                ->get(),
        ]);
    }

    public function usage(Request $request): View
    {
        [$organization, $member, $licence] = $this->managed($request);

        return view('pages.dashboard.organization.usage', [
            'title' => __('organization.console.usage.title'),
            'organization' => $organization,
            'member' => $member,
            'licence' => $licence,
            'canManage' => true,
            'summary' => $this->usage->summary($organization),
        ]);
    }

    public function exportUsage(Request $request): StreamedResponse
    {
        [$organization] = $this->managed($request);

        $csv = $this->usage->csv($organization);
        $filename = 'edugames-usage-'.$organization->slug.'-'.now()->format('Ymd-His').'.csv';

        return response()->streamDownload(static function () use ($csv): void {
            echo $csv;
        }, $filename, [
            'Content-Type' => 'text/csv; charset=UTF-8',
        ]);
    }

    public function billing(Request $request, CheckoutService $checkout, PublicPricingCatalogService $catalog, OrganizationInvoiceAvailability $invoiceAvailability): View
    {
        [$organization, $member, $licence] = $this->managed($request, evenClosed: true);
        $numbers = $this->capacity->numbers($licence);
        $plan = $licence?->plan;
        $maxSeats = $plan === null ? $numbers['paid'] : $this->quotes->maxOnlineSeats($plan);
        $minNextSeats = max(1, (int) $plan?->seat_min, $numbers['used']);
        $providerOptions = $checkout->licenceProviderOptions();
        $offered = $catalog->teamPlan();
        $invoices = $organization->invoices()
            ->orderByDesc('id')
            ->paginate(self::INVOICES_PER_PAGE)
            ->withQueryString();

        return view('pages.dashboard.organization.billing', [
            'title' => __('organization.console.billing.title'),
            'organization' => $organization,
            'member' => $member,
            'licence' => $licence,
            'terms' => $licence === null ? null : $this->licences->terms($licence),
            'canManage' => true,
            'seatSummary' => $this->seatSummary($licence),
            'renewalAwaitsReview' => $this->renewalAwaitsReview($organization, $licence),
            'orderOpen' => $licence === null && $this->openOrders($organization)->exists(),
            'ownOrderOpen' => $licence === null && $this->ownOrderOpen($organization, $member),
            'licenceEndedOn' => $licence === null ? $this->licenceEndedOn($organization) : null,
            'invoices' => $invoices,
            'showInvoices' => $invoiceAvailability->isOpen() || $invoices->total() > 0,
            // No plan is no headroom, never the global maximum.
            'maxSeats' => $maxSeats,
            // What may still be bought, not the band ceiling: `addSeatsQuote()` refuses
            // `seats_paid + added` above the band, and an input that offers the ceiling
            // sends the admin to a validation error for a figure the field allowed.
            'seatHeadroom' => $licence?->isUsable() === true ? max(0, $maxSeats - $numbers['paid']) : 0,
            // The renewal figure can never drop below the seats already in use:
            // `setSeatsNext()` clamps there, so the field states the same floor.
            'minNextSeats' => $minNextSeats,
            'nextSeats' => $licence === null || $plan === null ? $minNextSeats : max($minNextSeats, $this->licences->seatsForNextPeriod($licence, $plan)),
            'canPayNextPeriod' => $licence?->isUsable() === true
                && $offered !== null
                && $providerOptions !== []
                && $this->licences->purchaseRefusal($licence, $this->licences->seatsForNextPeriod($licence, $offered), (int) $offered->duration_months) === null,
            // The same rails the team purchase page offers; an empty field never picks one.
            'providerOptions' => $providerOptions,
            'defaultProvider' => $checkout->defaultLicenceProvider(),
            'seatsAwaitReview' => $licence instanceof OrganizationSubscription
                && $this->licences->awaitsReview($licence, OrganizationLicenceEntry::KIND_SEATS),
        ]);
    }

    /**
     * @return array{0: Organization, 1: OrganizationMember, 2: OrganizationSubscription|null}
     */
    private function context(Request $request): array
    {
        $member = OrganizationMember::query()
            ->with('organization')
            ->forConsole($request->user()?->getKey())
            ->when($request->has('organization'), function (Builder $memberships) use ($request): void {
                $uuid = $request->input('organization');
                $memberships->whereRelation('organization', 'uuid', is_string($uuid) ? $uuid : '');
            })
            ->first();

        abort_unless($member instanceof OrganizationMember, 404);

        $organization = $member->organization;
        abort_unless($organization instanceof Organization, 404);

        Gate::authorize('view', $organization);

        return [$organization, $member, $this->runningLicence($organization)];
    }

    /**
     * @return array{0: Organization, 1: OrganizationMember, 2: OrganizationSubscription|null}
     */
    private function managed(Request $request, bool $evenClosed = false): array
    {
        $organization = $this->schools->authorize($this->schools->forPage($request));
        Gate::authorize('manage', $organization);

        $member = OrganizationMember::query()
            ->where('organization_id', $organization->getKey())
            ->where('user_id', $request->user()?->getKey())
            ->unless($evenClosed, fn (Builder $membership) => $membership->withConsoleAccess())
            ->firstOrFail();

        return [$organization, $member, $this->runningLicence($organization)];
    }

    private function runningLicence(Organization $organization): ?OrganizationSubscription
    {
        $licence = $organization->currentLicence();

        return $licence?->isUsable() === true ? $licence : null;
    }

    /**
     * @return Builder<PaymentIntent>
     */
    private function openOrders(Organization $organization): Builder
    {
        return PaymentIntent::query()
            ->whereIn('organization_subscription_id', $organization->licences()->select('id'))
            ->where('status', 'pending');
    }

    private function ownOrderOpen(Organization $organization, OrganizationMember $member): bool
    {
        return $this->openOrders($organization)->where('user_id', $member->user_id)->exists();
    }

    private function licenceEndedOn(Organization $organization): ?Carbon
    {
        $licence = $organization->latestLicence();
        $endsAt = $licence?->current_period_ends_at;

        return $licence?->cancelled_at === null && $endsAt?->isPast() === true ? $endsAt : null;
    }

    private function renewalAwaitsReview(Organization $organization, ?OrganizationSubscription $licence): bool
    {
        $licence ??= $organization->licences()
            ->orderByDesc('current_period_ends_at')
            ->orderByDesc('id')
            ->first();

        return $licence instanceof OrganizationSubscription && $this->licences->renewalAwaitsReview($licence);
    }

    /**
     * @return array{paid:int, used:int, reserved:int, available:int, percent:int}
     */
    private function seatSummary(?OrganizationSubscription $licence): array
    {
        $numbers = $this->capacity->numbers($licence);

        return [
            'paid' => $numbers['paid'],
            'used' => $numbers['used'],
            'reserved' => $numbers['reserved'],
            'available' => $numbers['free'],
            'percent' => $numbers['paid'] > 0 ? (int) min(100, round($numbers['used'] / $numbers['paid'] * 100)) : 0,
        ];
    }
}
