<?php

namespace App\Http\Controllers\Organizations;

use App\Enums\OrganizationRole;
use App\Enums\SeatStatus;
use App\Http\Controllers\Controller;
use App\Http\Requests\Organizations\JoinOrganizationRequest;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\OrganizationJoinRequest;
use App\Models\OrganizationMember;
use App\Services\Organizations\InviteService;
use App\Services\Organizations\OrganizationNotificationService;
use App\Services\Organizations\OrganizationService;
use App\Services\Organizations\SeatService;
use App\Support\Localization;
use Illuminate\Contracts\View\View;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class OrganizationJoinController extends Controller
{
    public function __construct(
        private readonly InviteService $invites,
        private readonly OrganizationService $organizations,
        private readonly SeatService $seats,
        private readonly OrganizationNotificationService $notifications,
    ) {}

    /**
     * An unknown, expired or already-used token answers 404 without revealing whether
     * the invited address belongs to a registered account.
     *
     * The link itself only shows what the invite grants. Taking the seat is a POST:
     * a `GET` that mutates is reachable by any cross-site navigation, and the session
     * cookie is `SameSite=lax`, so following one link would otherwise be enough to
     * join a stranger's organization and stand down the personal plan.
     */
    public function show(Request $request, string $locale, string $token): View
    {
        $invite = $this->invites->findByToken($token);

        abort_unless($invite instanceof OrganizationInvite && $invite->isRedeemable(), 404);

        return view('pages.organizations.invite', [
            'title' => __('organization.invite.title'),
            'invite' => $invite->loadMissing(['organization:id,name']),
            'token' => $token,
            'emailMatches' => $invite->addressedTo($request->user()),
        ]);
    }

    public function accept(Request $request, string $locale, string $token): RedirectResponse
    {
        $invite = $this->invites->findByToken($token);

        abort_unless($invite instanceof OrganizationInvite && $invite->isRedeemable(), 404);

        // The token is a delivery mechanism, not an identity. A forwarded link must not
        // seat a stranger on a paid seat, and an `admin` invite would hand them the
        // school's management surface with it.
        abort_unless($invite->addressedTo($request->user()), 403, __('organization.errors.invite_email_mismatch'));

        // One unit of work: a seat conflict must roll the invite back to pending, or
        // the single-use token is burnt and the teacher can never redeem the link.
        DB::transaction(function () use ($invite, $request): void {
            $member = $this->invites->accept($invite, $request->user());
            $this->seats->activate($member);
        });

        return redirect()
            ->to(Localization::path('/dashboard/organization'))
            ->with('status', __('organization.flash.seat_activated'));
    }

    public function join(JoinOrganizationRequest $request): RedirectResponse
    {
        $organization = $this->organizations->findByJoinCode($request->joinCode());

        if (! $organization instanceof Organization) {
            // The attempted code is never logged: it is a shared secret.
            Log::info('organization.join.rejected', ['user_id' => (int) $request->user()->getKey()]);

            return back()->withErrors(['join_code' => __('organization.errors.join_code_invalid')]);
        }

        // A manager of this school has nothing to request, and queuing one exposes their
        // membership row to the rejection path's cleanup.
        $holdsManagement = OrganizationMember::query()
            ->where('organization_id', $organization->getKey())
            ->where('user_id', $request->user()->getKey())
            ->whereIn('role', OrganizationRole::managerValues())
            ->exists();

        if ($holdsManagement) {
            return redirect()->to(Localization::path('/dashboard/organization'));
        }

        if ($organization->join_requires_approval) {
            // No membership row until the request is approved: `OrganizationPolicy::view`
            // grants on row existence, so creating one here hands the school console to
            // anyone who guessed the code, and a rejection would not take it back.
            OrganizationJoinRequest::query()->updateOrCreate(
                [
                    'organization_id' => $organization->getKey(),
                    'user_id' => $request->user()->getKey(),
                ],
                [
                    'status' => OrganizationJoinRequest::STATUS_PENDING,
                    'decided_by_user_id' => null,
                    'decided_at' => null,
                ],
            );

            foreach ($this->notifications->managers($organization) as $admin) {
                $this->notifications->joinRequested($admin, $organization, $request->user());
            }

            return back()->with('status', __('organization.flash.join_request_sent'));
        }

        // One unit of work, like `accept()`: a seat conflict must not leave a bare
        // membership row behind, which `OrganizationPolicy::view()` grants on.
        DB::transaction(function () use ($organization, $request): void {
            $member = OrganizationMember::query()->firstOrCreate(
                [
                    'organization_id' => $organization->getKey(),
                    'user_id' => $request->user()->getKey(),
                ],
                [
                    'role' => OrganizationRole::Teacher->value,
                    'seat_status' => SeatStatus::Removed->value,
                    'joined_via' => 'join_code',
                ],
            );

            $this->seats->activate($member);
        });

        return redirect()
            ->to(Localization::path('/dashboard/organization'))
            ->with('status', __('organization.flash.seat_activated'));
    }

    /**
     * Explicit forfeit of the remaining personal period, from the reservation banner.
     */
    public function forfeitPersonal(Request $request): RedirectResponse
    {
        $member = OrganizationMember::query()
            ->where('user_id', $request->user()->getKey())
            ->where('seat_status', SeatStatus::PendingPersonalExpiry->value)
            ->first();

        abort_unless($member instanceof OrganizationMember, 404);

        $this->seats->activate($member, forfeitPersonal: true, ignoreCooldown: true);

        return back()->with('status', __('organization.flash.seat_activated'));
    }
}
