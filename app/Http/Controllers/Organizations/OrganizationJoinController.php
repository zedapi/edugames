<?php

namespace App\Http\Controllers\Organizations;

use App\Enums\SeatStatus;
use App\Exceptions\Organizations\SeatConflictException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Organizations\JoinOrganizationRequest;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\OrganizationMember;
use App\Services\Organizations\InviteService;
use App\Services\Organizations\OrganizationService;
use App\Services\Organizations\SeatService;
use App\Support\ApiResponse;
use App\Support\Localization;
use Illuminate\Contracts\View\View;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

class OrganizationJoinController extends Controller
{
    private const WRONG_CODES_A_MINUTE = 5;

    public function __construct(
        private readonly InviteService $invites,
        private readonly OrganizationService $organizations,
        private readonly SeatService $seats,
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

        abort_unless($invite instanceof OrganizationInvite && $this->invites->isOpenFor($invite), 404);

        return view('pages.organizations.invite', [
            'title' => __('organization.invite.title'),
            'invite' => $invite->loadMissing(['organization:id,name']),
            'token' => $token,
            'emailMatches' => $invite->addressedTo($request->user()),
        ]);
    }

    public function accept(Request $request, string $locale, string $token): RedirectResponse|JsonResponse
    {
        $invite = $this->invites->findByToken($token);

        if (! $invite instanceof OrganizationInvite || ! $this->invites->isOpenFor($invite)) {
            $wait = $this->wrongCodeWait($request);

            return $wait !== null && $request->expectsJson()
                ? ApiResponse::rateLimit($wait, ['Retry-After' => $wait])
                : abort(404);
        }

        // The token is a delivery mechanism, not an identity. A forwarded link must not
        // seat a stranger on a paid seat, and an `admin` invite would hand them the
        // school's management surface with it.
        abort_unless($invite->addressedTo($request->user()), 403, __('organization.errors.invite_email_mismatch'));

        // One unit of work: a seat conflict must roll the invite back to pending, or
        // the single-use token is burnt and the teacher can never redeem the link.
        $this->seats->acceptInvite($invite, $request->user());

        return redirect()
            ->to(Localization::path('/dashboard/organization').'?organization='.$invite->organization?->uuid)
            ->with('status', __('organization.flash.seat_activated'));
    }

    public function join(JoinOrganizationRequest $request): RedirectResponse|JsonResponse
    {
        $organization = $this->organizations->findByJoinCode($request->joinCode());

        if (! $organization instanceof Organization) {
            // The attempted code is never logged: it is a shared secret.
            Log::info('organization.join.rejected', ['user_id' => (int) $request->user()->getKey()]);

            $wait = $this->wrongCodeWait($request);

            if ($wait !== null && $request->expectsJson()) {
                return ApiResponse::rateLimit($wait, ['Retry-After' => $wait]);
            }

            return back()
                ->withInput($request->only('join_code'))
                ->with('join_code_wait', $wait !== null)
                ->withErrors(['join_code' => $wait === null
                    ? __('organization.errors.join_code_invalid')
                    : trans_choice('organization.errors.join_too_many_attempts', (int) ceil($wait / 60))]);
        }

        return $this->organizations->requestToJoin($organization, $request->user())
            ? back()->with('status', __('organization.flash.join_request_sent'))
            : redirect()->to(Localization::path('/dashboard/organization').'?organization='.$organization->uuid);
    }

    /**
     * The seconds to wait once the address has spent its wrong codes, or null.
     */
    private function wrongCodeWait(Request $request): ?int
    {
        $key = 'org.join.wrong|'.($request->ip() ?: 'unknown');

        if (RateLimiter::tooManyAttempts($key, self::WRONG_CODES_A_MINUTE)) {
            return max(1, RateLimiter::availableIn($key));
        }

        RateLimiter::hit($key);

        return null;
    }

    /**
     * Explicit forfeit of the remaining personal period, from the reservation banner.
     */
    public function forfeitPersonal(Request $request): RedirectResponse
    {
        $member = OrganizationMember::query()
            ->where('user_id', $request->user()->getKey())
            ->where('seat_status', SeatStatus::PendingPersonalExpiry->value)
            ->when($request->filled('member'), fn ($own) => $own->whereKey((int) $request->input('member')))
            ->first();

        abort_unless($member instanceof OrganizationMember, 404);

        try {
            $this->seats->activate($member, forfeitPersonal: true, ignoreCooldown: true);
        } catch (SeatConflictException $refusal) {
            $request->session()->flash('ask_school_administrator', ! $member->managesOrganization()
                && in_array($refusal->reason, [SeatConflictException::LICENCE_INACTIVE, SeatConflictException::NO_FREE_SEAT], true));

            throw $refusal;
        }

        return back()->with('status', __('organization.flash.seat_activated'));
    }
}
