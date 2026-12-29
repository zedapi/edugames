<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Enums\OrganizationRole;
use App\Enums\SeatStatus;
use App\Exceptions\Organizations\SeatConflictException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Organizations\UpdateOrganizationMemberRequest;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Services\Organizations\InviteService;
use App\Services\Organizations\OrganizationLicenceService;
use App\Services\Organizations\OrganizationUsageService;
use App\Services\Organizations\SeatService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;

class OrganizationMemberApiController extends Controller
{
    public function __construct(
        private readonly OrganizationUsageService $usage,
        private readonly OrganizationLicenceService $licences,
    ) {}

    public function index(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('manage', $organization);

        $members = OrganizationMember::query()
            ->with('user:id,name,email')
            ->where('organization_id', $organization->getKey())
            ->orderBy('id')
            ->paginate(25);

        return ApiResponse::success('members_listed', 'organization.members_listed', [
            'members' => $members->getCollection()->map(fn (OrganizationMember $member): array => [
                'id' => (int) $member->getKey(),
                'name' => (string) ($member->user->name ?? ''),
                'email' => (string) ($member->user->email ?? ''),
                'role' => $member->role->value,
                'seat_status' => $member->seat_status->value,
                'seat_activated_at' => $member->seat_activated_at?->toIso8601String(),
            ])->all(),
            'meta' => [
                'current_page' => $members->currentPage(),
                'last_page' => $members->lastPage(),
                'total' => $members->total(),
            ],
        ]);
    }

    public function usage(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('manage', $organization);

        return ApiResponse::success('usage_listed', 'organization.usage_listed', $this->usage->summary($organization));
    }

    public function seatQuote(Request $request, Organization $organization): JsonResponse
    {
        Gate::authorize('manageBilling', $organization);

        $licence = $organization->currentLicence();

        if ($licence === null || $licence->plan === null) {
            return ApiResponse::error('licence_inactive', 'organization.errors.licence_inactive', 409);
        }

        try {
            $quote = $this->licences->seatsQuote($licence, $licence->plan, max(1, (int) $request->integer('seats')));
        } catch (SeatConflictException $exception) {
            return ApiResponse::error($exception->reason, 'organization.errors.'.$exception->reason, 409, replace: $exception->context);
        }

        return ApiResponse::success('seat_quote', 'organization.quote_ready', [
            'added_seats' => $quote['added_seats'],
            'seats' => $quote['seats'],
            'unit_price_minor' => $quote['unit_price_minor'],
            'total_gross_minor' => $quote['total_gross_minor'],
            'remaining_days' => $quote['remaining_days'],
            'currency' => $quote['currency'],
        ]);
    }

    public function update(UpdateOrganizationMemberRequest $request, Organization $organization, OrganizationMember $member): JsonResponse
    {
        Gate::authorize('manage', $organization);
        abort_unless((int) $member->organization_id === (int) $organization->getKey(), 404);

        try {
            // One unit of work, like the web sibling: a refused seat action must not
            // leave the role change applied while the response reports the conflict.
            DB::transaction(function () use ($request, $member): void {
                if ($request->filled('role')) {
                    Gate::authorize('changeRole', $member);
                    $member->forceFill(['role' => OrganizationRole::normalize($request->input('role'))->value])->save();
                    app(InviteService::class)->revokeOutrankedBy($member, $request->user());
                }

                $action = (string) $request->input('seat_action', '');

                if ($action === '') {
                    return;
                }

                Gate::authorize('manage', $member);
                $seats = app(SeatService::class);

                // Each seat service call no-ops outside its own state, so the state is
                // resolved here; otherwise a rejected action still answers 200 success.
                $status = SeatStatus::normalize($member->seat_status);

                if ($status !== SeatStatus::Removed || $member->expiredWhileSuspended()) {
                    Gate::authorize('suspendOrResume', $member);
                }

                match (true) {
                    $action === 'suspend' && $status === SeatStatus::Active => $seats->suspend($member),
                    $action === 'resume' && $member->awaitsResume() => $seats->resume($member),
                    $action === 'resume' && $status === SeatStatus::Removed => $seats->activate($member),
                    default => throw SeatConflictException::of(SeatConflictException::SEAT_NOT_HELD),
                };
            });
        } catch (SeatConflictException $exception) {
            // Answered in this endpoint's own envelope rather than the exception's, so
            // the JSON contract stays the one the console already parses.
            return ApiResponse::error($exception->reason, 'organization.errors.'.$exception->reason, 409);
        }

        $member->refresh();

        return ApiResponse::success('member_updated', 'organization.flash.member_updated', [
            'id' => (int) $member->getKey(),
            'role' => $member->role->value,
            'seat_status' => $member->seat_status->value,
        ]);
    }

    public function destroy(Request $request, Organization $organization, OrganizationMember $member): JsonResponse
    {
        Gate::authorize('manage', $organization);
        abort_unless((int) $member->organization_id === (int) $organization->getKey(), 404);
        Gate::authorize('delete', $member);

        // A management role outlives its seat, so refusing on the seat alone leaves a
        // seatless admin — the state an ownership transfer produces — unremovable here
        // while `manage` still answers yes for them.
        if (! $member->hasConsoleAccess() && ! $member->expiredWhileSuspended()) {
            return ApiResponse::error(
                'seat_not_held',
                'organization.errors.seat_not_held',
                409,
            );
        }

        app(SeatService::class)->release($member, OrganizationMember::RELEASE_ADMIN_REMOVED);

        return ApiResponse::success('seat_released', 'organization.flash.member_removed', [
            'seat_status' => SeatStatus::Removed->value,
        ]);
    }
}
