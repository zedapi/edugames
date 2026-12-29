<?php

namespace App\Http\Controllers\Organizations;

use App\Enums\OrganizationRole;
use App\Exceptions\Organizations\SeatConflictException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Organizations\DecideJoinRequestRequest;
use App\Http\Requests\Organizations\StoreOrganizationInvitesRequest;
use App\Http\Requests\Organizations\StoreOrganizationSeatsRequest;
use App\Http\Requests\Organizations\UpdateOrganizationMemberRequest;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\OrganizationJoinRequest;
use App\Models\OrganizationMember;
use App\Services\Billing\CheckoutService;
use App\Services\Organizations\InviteService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationQuoteService;
use App\Services\Organizations\OrganizationService;
use App\Services\Organizations\SeatService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Validation\ValidationException;

class OrganizationMemberController extends Controller
{
    public function __construct(
        private readonly SeatService $seats,
        private readonly InviteService $invites,
        private readonly OrganizationService $organizations,
        private readonly OrganizationLicenceService $licences,
        private readonly OrganizationQuoteService $quotes,
    ) {}

    public function invite(StoreOrganizationInvitesRequest $request): RedirectResponse
    {
        $organization = $this->managedOrganization($request);
        $licence = $organization->currentLicence();
        $emails = $request->emails();
        $role = $request->role();

        // Promotion to admin belongs to the owner alone (OrganizationMemberPolicy::
        // changeRole); an invite must not become a second, ungated path to it.
        if ($role === OrganizationRole::Admin
            && (int) $organization->owner_user_id !== (int) $request->user()?->getKey()) {
            throw ValidationException::withMessages([
                'role' => __('organization.errors.owner_only_admin_role'),
            ]);
        }

        // An absent or lapsed licence is zero seats, never unlimited ones: an
        // organization whose checkout was abandoned must not be able to issue invites.
        if ($licence === null || ! $licence->isUsable()) {
            throw ValidationException::withMessages([
                'emails' => __('organization.errors.licence_inactive'),
            ]);
        }

        try {
            $issued = $this->invites->issueWithinSeats($organization, $licence, $emails, $role, $request->user());
        } catch (SeatConflictException) {
            throw ValidationException::withMessages([
                'emails' => __('organization.errors.licence_inactive'),
            ]);
        }

        if ($issued === null) {
            throw ValidationException::withMessages([
                'emails' => __('organization.errors.no_free_seat'),
            ]);
        }

        if ($issued === []) {
            throw ValidationException::withMessages(['emails' => __('auth.validation.email_format')]);
        }

        $sent = count($issued);
        $response = back()->with('status', __('organization.flash.invites_sent', ['count' => $sent]));
        $distinct = array_unique(array_map(static fn (string $email): string => strtolower(trim($email)), $emails));

        return count($distinct) > $sent
            ? $response->withErrors(['emails' => __('auth.validation.email_format')])
            : $response;
    }

    public function revokeInvite(Request $request, string $locale, int $invite): RedirectResponse
    {
        $organization = $this->managedOrganization($request);

        $model = OrganizationInvite::query()
            ->where('organization_id', $organization->getKey())
            ->whereKey($invite)
            ->firstOrFail();

        $this->invites->revoke($model, $request->user());

        return back()->with('status', __('organization.flash.invite_revoked'));
    }

    /**
     * `$locale` is bound positionally by the localized route prefix, so it must be
     * declared before the model or the model parameter receives the locale string.
     */
    public function update(UpdateOrganizationMemberRequest $request, string $locale, OrganizationMember $member): RedirectResponse
    {
        // One unit of work: a refused seat action must not leave the role change
        // applied while the response reports failure.
        $this->seats->change(
            $member,
            $request->user(),
            $request->filled('role') ? OrganizationRole::normalize($request->input('role')) : null,
            (string) $request->input('seat_action', ''),
        );

        return back()->with('status', __('organization.flash.member_updated'));
    }

    public function destroy(Request $request, string $locale, OrganizationMember $member): RedirectResponse
    {
        $this->seats->remove($member, $request->user());

        return back()->with('status', __('organization.flash.member_removed'));
    }

    public function leave(Request $request): RedirectResponse
    {
        // A membership that no longer holds a seat must still be leavable. Releasing is
        // idempotent, and refusing it strands the teacher: the console is closed to a
        // seatless row, so a 404 here leaves them unable to leave or to join anywhere.
        // The scope by `user_id` keeps the posted id from naming somebody else's
        // membership, and a page that names none is never guessed for.
        $memberships = OrganizationMember::query()
            ->where('user_id', $request->user()->getKey())
            ->when($request->filled('member'), fn ($named) => $named->whereKey((int) $request->input('member')))
            ->limit(2)
            ->get();

        abort_unless($memberships->count() === 1, 404);

        $this->seats->leave($memberships->first(), $request->user());

        return back()->with('status', __('organization.flash.left_organization'));
    }

    public function rotateJoinCode(Request $request): RedirectResponse
    {
        $organization = $this->managedOrganization($request);
        $this->organizations->rotateJoinCode($organization, $request->user());

        return back()->with('status', __('organization.flash.join_code_rotated'));
    }

    public function decideJoinRequest(DecideJoinRequestRequest $request, string $locale, OrganizationJoinRequest $joinRequest): RedirectResponse
    {
        $organization = $this->managedOrganization($request);
        abort_unless((int) $joinRequest->organization_id === (int) $organization->getKey(), 404);

        $approve = $request->approves();
        $this->organizations->decideJoinRequest($joinRequest, $request->user(), $approve, $request->version());

        return back()->with('status', __($approve
            ? 'organization.flash.join_request_approved'
            : 'organization.flash.join_request_rejected'));
    }

    public function storeSeats(StoreOrganizationSeatsRequest $request): RedirectResponse
    {
        $organization = $this->managedOrganization($request);
        Gate::authorize('manageBilling', $organization);

        $licence = $organization->currentLicence();
        abort_unless($licence !== null, 404);

        // An absent or lapsed licence is zero seats, never chargeable ones: `addSeats()`
        // refuses after the provider has already captured, and `confirmPaid()` swallows
        // that refusal into a reconciliation log rather than a refund.
        abort_unless($licence->isUsable(), 409, __('organization.errors.licence_inactive'));

        if ($request->filled('seats_next')) {
            $saved = $this->licences->setSeatsNext($licence, (int) $request->integer('seats_next'));

            return back()->with('status', __('organization.flash.seats_next_saved', [
                'seats' => (int) $saved->seats_next,
                'date' => $saved->current_period_ends_at?->format('d.m.Y') ?: '—',
            ]));
        }

        $plan = $licence->plan;
        abort_unless($plan !== null, 404);

        $quote = $this->quotes->addSeatsQuote(
            $plan,
            (int) $licence->seats_paid,
            (int) $request->integer('added_seats'),
            $licence->current_period_starts_at ?: now(),
            $licence->current_period_ends_at ?: now()->addMonthNoOverflow(),
        );

        $result = app(CheckoutService::class)->createOrganizationIntent(
            $request->user(),
            $licence,
            $plan,
            $quote,
            (string) $request->input('payment_method', ''),
            $request->ip(),
        );

        $url = (string) ($result['checkout']['url'] ?? '');

        return $url === ''
            ? back()->with('status', __('organization.flash.seats_requested'))
            : redirect()->away($url);
    }

    private function managedOrganization(Request $request): Organization
    {
        if ($request->has('organization')) {
            $uuid = $request->input('organization');
            $organization = Organization::query()->where('uuid', is_string($uuid) ? $uuid : '')->firstOrFail();
            Gate::authorize('manage', $organization);

            return $organization;
        }

        $managed = OrganizationMember::query()
            ->with('organization')
            ->forConsole($request->user()?->getKey())
            ->get()
            ->map(fn (OrganizationMember $member): ?Organization => $member->organization)
            ->filter(fn (?Organization $organization): bool => $organization instanceof Organization && Gate::allows('manage', $organization));

        abort_if($managed->isEmpty(), 403);

        if ($managed->count() > 1) {
            throw ValidationException::withMessages(['seats' => __('organization.errors.page_outdated')]);
        }

        return $managed->first();
    }
}
