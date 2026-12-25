<?php

namespace App\Http\Controllers\Organizations;

use App\Enums\OrganizationRole;
use App\Enums\SeatStatus;
use App\Exceptions\Organizations\SeatConflictException;
use App\Http\Controllers\Controller;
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
use Illuminate\Support\Facades\DB;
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
        $this->assertSameOrganization($request, $member);

        // One unit of work: a refused seat action must not leave the role change
        // applied while the response reports failure.
        DB::transaction(function () use ($request, $member): void {
            if ($request->filled('role')) {
                Gate::authorize('changeRole', $member);
                $member->forceFill(['role' => OrganizationRole::normalize($request->input('role'))->value])->save();
                $this->invites->revokeOutrankedBy($member, $request->user());
            }

            $action = (string) $request->input('seat_action', '');

            if ($action === '') {
                return;
            }

            Gate::authorize('manage', $member);

            // Each seat service call no-ops outside its own state, so the state has to
            // be resolved here; otherwise a rejected action still flashes success.
            $status = SeatStatus::normalize($member->seat_status);

            if ($status !== SeatStatus::Removed || $member->expiredWhileSuspended()) {
                Gate::authorize('suspendOrResume', $member);
            }

            match (true) {
                $action === 'suspend' && $status === SeatStatus::Active => $this->seats->suspend($member),
                $action === 'resume' && $member->awaitsResume() => $this->seats->resume($member),
                $action === 'resume' && $status === SeatStatus::Removed => $this->seats->activate($member),
                default => throw SeatConflictException::of(SeatConflictException::SEAT_NOT_HELD),
            };
        });

        return back()->with('status', __('organization.flash.member_updated'));
    }

    public function destroy(Request $request, string $locale, OrganizationMember $member): RedirectResponse
    {
        $this->assertSameOrganization($request, $member);
        Gate::authorize('delete', $member);

        $this->seats->release($member, OrganizationMember::RELEASE_ADMIN_REMOVED);

        return back()->with('status', __('organization.flash.member_removed'));
    }

    public function leave(Request $request): RedirectResponse
    {
        // A membership that no longer holds a seat must still be leavable. Releasing is
        // idempotent, and refusing it strands the teacher: the console is closed to a
        // seatless row, so a 404 here leaves them unable to leave or to join anywhere.
        $query = OrganizationMember::query()->where('user_id', $request->user()->getKey());

        // The form names the membership it was rendered for. Without it a teacher who
        // belongs to two schools has the cooldown and the role revocation applied to
        // whichever row this ordering happens to reach first. The scope by `user_id`
        // above is what keeps the posted id from naming somebody else's membership.
        $memberId = (int) $request->input('member');

        if ($memberId > 0) {
            $query->whereKey($memberId);
        } else {
            $query
                ->orderByRaw('CASE WHEN held_seat_user_id IS NULL THEN 1 ELSE 0 END')
                ->orderBy('id');
        }

        $member = $query->first();

        abort_unless($member instanceof OrganizationMember, 404);
        Gate::authorize('leave', $member);

        $this->seats->release($member, OrganizationMember::RELEASE_MEMBER_LEFT);

        return back()->with('status', __('organization.flash.left_organization'));
    }

    public function rotateJoinCode(Request $request): RedirectResponse
    {
        $organization = $this->managedOrganization($request);
        $this->organizations->rotateJoinCode($organization, $request->user());

        return back()->with('status', __('organization.flash.join_code_rotated'));
    }

    public function decideJoinRequest(Request $request, string $locale, OrganizationJoinRequest $joinRequest): RedirectResponse
    {
        $organization = $this->managedOrganization($request);
        abort_unless((int) $joinRequest->organization_id === (int) $organization->getKey(), 404);

        $approve = $request->input('decision') === 'approve';

        // The decision and the seat are one unit of work: an approval that cannot take
        // a seat must leave the request pending rather than approved-but-unseated.
        DB::transaction(function () use ($approve, $joinRequest, $organization, $request): void {
            $locked = OrganizationJoinRequest::query()
                ->whereKey($joinRequest->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($locked->status === OrganizationJoinRequest::STATUS_PENDING, 404);

            $locked->forceFill([
                'status' => $approve ? OrganizationJoinRequest::STATUS_APPROVED : OrganizationJoinRequest::STATUS_REJECTED,
                'decided_by_user_id' => $request->user()->getKey(),
                'decided_at' => now(),
            ])->save();

            if (! $approve) {
                // `OrganizationPolicy::view` grants on row existence, so the seatless row
                // goes; a release that carries a rejoin cooldown or a suspension predates the
                // request and stays, or the rejection would reset it and the mirror's bucket.
                OrganizationMember::query()
                    ->where('organization_id', $organization->getKey())
                    ->where('user_id', $locked->user_id)
                    ->whereNotIn('seat_status', SeatStatus::seatConsumingValues())
                    // An owner row is seatless by construction and an admin row survives its
                    // seat, so an unfiltered delete lets one manager strip another of the only
                    // row every policy reads, with no path that rebuilds it.
                    ->whereNotIn('role', OrganizationRole::managerValues())
                    ->whereNot(fn ($released) => $released
                        ->whereNotNull('seat_released_at')
                        ->whereIn('seat_released_reason', [
                            OrganizationMember::RELEASE_ADMIN_REMOVED,
                            OrganizationMember::RELEASE_MEMBER_LEFT,
                            OrganizationMember::RELEASE_EXPIRED_WHILE_SUSPENDED,
                        ]))
                    ->delete();

                return;
            }

            $member = OrganizationMember::query()->firstOrCreate(
                [
                    'organization_id' => $organization->getKey(),
                    'user_id' => $locked->user_id,
                ],
                [
                    'role' => OrganizationRole::Teacher->value,
                    'seat_status' => SeatStatus::Removed->value,
                    'joined_via' => 'join_code',
                ],
            );

            $this->seats->activate($member);
        });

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
        // Same selector the console page renders from, so a form can never act on a
        // different school than the one it was rendered for.
        $member = OrganizationMember::query()
            ->with('organization')
            ->forConsole($request->user()?->getKey())
            ->first();

        abort_unless($member instanceof OrganizationMember, 403);

        $organization = $member->organization;
        abort_unless($organization instanceof Organization, 404);

        Gate::authorize('manage', $organization);

        return $organization;
    }

    /**
     * The organization gate runs before the member-level ones, the way
     * `OrganizationMemberApiController` runs it: `OrganizationMemberPolicy` reads the
     * actor's role alone, so without this a suspended school stays mutable for its own
     * managers on the web surface while `/api/v1` refuses the same request.
     */
    private function assertSameOrganization(Request $request, OrganizationMember $member): void
    {
        $actor = OrganizationMember::query()
            ->with('organization')
            ->where('organization_id', $member->organization_id)
            ->where('user_id', $request->user()?->getKey())
            ->first();

        abort_unless($actor instanceof OrganizationMember, 403);

        $organization = $actor->organization;
        abort_unless($organization instanceof Organization, 404);

        Gate::authorize('manage', $organization);
    }
}
