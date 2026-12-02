<?php

namespace App\Http\Controllers\Api\V1\Organizations;

use App\Enums\OrganizationRole;
use App\Exceptions\Organizations\SeatConflictException;
use App\Http\Controllers\Controller;
use App\Http\Requests\Organizations\StoreOrganizationInvitesRequest;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Services\Organizations\InviteService;
use App\Support\ApiResponse;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;

class OrganizationInviteApiController extends Controller
{
    public function __construct(
        private readonly InviteService $invites,
    ) {}

    public function store(StoreOrganizationInvitesRequest $request, Organization $organization): JsonResponse
    {
        Gate::authorize('manage', $organization);

        $emails = $request->emails();
        $role = $request->role();

        // Promotion to admin belongs to the owner alone; the JSON path must not become
        // a second, ungated route to it.
        if ($role === OrganizationRole::Admin
            && (int) $organization->owner_user_id !== (int) $request->user()?->getKey()) {
            return ApiResponse::error('owner_only_admin_role', 'organization.errors.owner_only_admin_role', 403);
        }

        $licence = $organization->currentLicence();

        // An absent or lapsed licence is zero seats, never unlimited ones.
        if ($licence === null || ! $licence->isUsable()) {
            return ApiResponse::error('licence_inactive', 'organization.errors.licence_inactive', 409);
        }

        try {
            $issued = $this->invites->issueWithinSeats($organization, $licence, $emails, $role, $request->user());
        } catch (SeatConflictException) {
            return ApiResponse::error('licence_inactive', 'organization.errors.licence_inactive', 409);
        }

        if ($issued === null) {
            return ApiResponse::error('no_free_seat', 'organization.errors.no_free_seat', 409);
        }

        return ApiResponse::success(
            'invites_issued',
            'organization.flash.invites_sent',
            [
                'invites' => array_map(static fn (array $entry): array => [
                    'id' => (int) $entry['invite']->getKey(),
                    'email' => (string) $entry['invite']->email,
                    'role' => OrganizationRole::normalize($entry['invite']->role)->value,
                    'expires_at' => $entry['invite']->expires_at->toIso8601String(),
                ], $issued),
            ],
            201,
            replace: ['count' => count($issued)],
        );
    }

    public function destroy(Request $request, Organization $organization, int $invite): JsonResponse
    {
        Gate::authorize('manage', $organization);

        $model = OrganizationInvite::query()
            ->where('organization_id', $organization->getKey())
            ->whereKey($invite)
            ->first();

        abort_unless($model instanceof OrganizationInvite, 404);

        $this->invites->revoke($model, $request->user());

        return ApiResponse::success('invite_revoked', 'organization.flash.invite_revoked', [
            'id' => (int) $model->getKey(),
            'status' => (string) $model->status,
        ]);
    }
}
