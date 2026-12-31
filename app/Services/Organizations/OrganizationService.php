<?php

namespace App\Services\Organizations;

use App\Enums\OrganizationRole;
use App\Enums\SeatStatus;
use App\Exceptions\Organizations\SeatConflictException;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\OrganizationJoinRequest;
use App\Models\OrganizationMember;
use App\Models\User;
use App\Services\Admin\AdminAuditLogService;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class OrganizationService
{
    /**
     * Ambiguous glyphs are excluded so a code read aloud in a staff room cannot be
     * mistyped as a different, valid code.
     */
    private const JOIN_CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    private const HOURS_AFTER_REFUSAL = 24;

    public function __construct(
        private readonly OrganizationAddressResolver $addresses,
        private readonly OrganizationAuditService $audit,
        private readonly InviteService $invites,
        private readonly SeatService $seats,
        private readonly SeatCapacityService $capacity,
        private readonly OrganizationNotificationService $notifications,
        private readonly AdminAuditLogService $adminAudit,
    ) {}

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function create(User $owner, array $attributes): Organization
    {
        $address = $this->addresses->resolve($attributes, $owner->preferredLocale());

        return DB::transaction(function () use ($owner, $attributes, $address): Organization {
            $name = trim((string) $attributes['name']);

            $organization = Organization::query()->create([
                'uuid' => (string) Str::uuid(),
                'name' => $name,
                'slug' => $this->uniqueSlug($name),
                'owner_user_id' => $owner->getKey(),
                'type' => $this->normalizeType($attributes['type'] ?? null),
                'country_id' => $address['country_id'],
                'region_id' => $address['region_id'],
                'district_id' => $address['district_id'],
                'region_label' => $address['region_label'],
                'district_label' => $address['district_label'],
                'contact_phone' => trim((string) ($attributes['contact_phone'] ?? '')),
                'student_count' => $this->intOrNull($attributes['student_count'] ?? null),
                'join_requires_approval' => true,
                'status' => 'active',
            ]);

            $this->rotateJoinCode($organization, $owner, audit: false);

            OrganizationMember::query()->create([
                'organization_id' => $organization->getKey(),
                'user_id' => $owner->getKey(),
                'role' => OrganizationRole::Owner->value,
                'job_title' => $this->textOrNull($attributes['job_title'] ?? null, 120),
                'seat_status' => SeatStatus::Removed->value,
                'joined_via' => 'admin',
            ]);

            $this->audit->record($organization, 'organization.created', (int) $owner->getKey(), (int) $owner->getKey(), [
                'type' => $organization->type,
            ]);

            return $organization->refresh();
        });
    }

    /**
     * Writes only from the state the caller saw. False when somebody changed it meanwhile.
     */
    public function changeStatus(Organization $organization, string $from, string $to, User $admin): bool
    {
        return DB::transaction(function () use ($organization, $from, $to, $admin): bool {
            $changed = Organization::query()
                ->whereKey($organization->getKey())
                ->where('status', $from)
                ->update(['status' => $to]) === 1;

            if ($changed) {
                $this->recordStatusChange($organization, $from, $to, $admin);
            }

            return $changed;
        });
    }

    public function recordStatusChange(Organization $organization, string $from, string $to, User $admin): void
    {
        $this->adminAudit->record(
            $admin,
            $organization->owner,
            'organization.status_changed',
            __('admin.audit.summaries.organization_status_changed'),
            before: ['organization_status' => $from],
            after: ['organization_id' => (int) $organization->getKey(), 'organization_status' => $to],
        );
    }

    /**
     * `owner_user_id` and the `owner` membership row are two records of one fact, and
     * only the second is read by every policy and console screen. Moving one without
     * the other leaves the previous owner in full control and the new owner with no
     * access at all, so the transfer moves both or neither.
     */
    public function syncOwnerMembership(Organization $organization, ?int $previousOwnerId = null): void
    {
        $ownerId = (int) $organization->owner_user_id;

        if ($ownerId === 0 || $previousOwnerId === $ownerId) {
            return;
        }

        DB::transaction(function () use ($organization, $ownerId, $previousOwnerId): void {
            $this->capacity->lockSchoolAndLicence((int) $organization->getKey());
            $this->revokePendingAdminInvites($organization);

            OrganizationMember::query()
                ->where('organization_id', $organization->getKey())
                ->whereIn('user_id', array_filter([$ownerId, (int) $previousOwnerId]))
                ->orderBy('id')
                ->lockForUpdate()
                ->get(['id']);

            if ($previousOwnerId !== null && $previousOwnerId !== 0) {
                OrganizationMember::query()
                    ->where('organization_id', $organization->getKey())
                    ->where('user_id', $previousOwnerId)
                    ->where('role', OrganizationRole::Owner->value)
                    ->update(['role' => OrganizationRole::Admin->value]);
            }

            $member = OrganizationMember::query()->firstOrCreate(
                [
                    'organization_id' => $organization->getKey(),
                    'user_id' => $ownerId,
                ],
                [
                    'role' => OrganizationRole::Owner->value,
                    'seat_status' => SeatStatus::Removed->value,
                    'joined_via' => 'admin',
                ],
            );

            if (OrganizationRole::normalize($member->role) !== OrganizationRole::Owner) {
                $member->forceFill(['role' => OrganizationRole::Owner->value])->save();
            }

            $this->audit->record($organization, 'organization.owner_transferred', null, $ownerId, [
                'previous_owner_user_id' => $previousOwnerId,
            ]);
        }, 3);
    }

    private function revokePendingAdminInvites(Organization $organization): void
    {
        OrganizationInvite::query()
            ->where('organization_id', $organization->getKey())
            ->where('status', OrganizationInvite::STATUS_PENDING)
            ->where('role', OrganizationRole::Admin->value)
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->each(function (OrganizationInvite $invite): void {
                $this->invites->revoke($invite, null);
            });
    }

    public function rotateJoinCode(Organization $organization, ?User $actor = null, bool $audit = true): Organization
    {
        $ttlDays = max(1, (int) config('organizations.join_code_ttl_days', 90));

        for ($attempt = 0; $attempt < 12; $attempt++) {
            $code = $this->generateJoinCode();

            // The unique index spans soft-deleted rows, so the probe must too.
            if (Organization::withTrashed()->where('join_code', $code)->exists()) {
                continue;
            }

            $organization->forceFill([
                'join_code' => $code,
                'join_code_expires_at' => now()->addDays($ttlDays),
            ])->save();

            if ($audit) {
                $this->audit->record($organization, 'organization.join_code_rotated', $actor?->getKey());
            }

            return $organization;
        }

        throw new \RuntimeException('Could not allocate a unique organization join code.');
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    public function updateProfile(Organization $organization, array $attributes, ?User $actor = null): Organization
    {
        $address = $this->addresses->resolve($attributes, app()->getLocale());

        $organization->forceFill([
            'name' => trim((string) ($attributes['name'] ?? $organization->name)),
            'type' => $this->normalizeType($attributes['type'] ?? $organization->type),
            'country_id' => $address['country_id'],
            'region_id' => $address['region_id'],
            'district_id' => $address['district_id'],
            'region_label' => $address['region_label'],
            'district_label' => $address['district_label'],
            'contact_phone' => trim((string) ($attributes['contact_phone'] ?? $organization->contact_phone)),
            'student_count' => $this->intOrNull($attributes['student_count'] ?? $organization->student_count),
        ])->save();

        $this->audit->record($organization, 'organization.updated', $actor?->getKey());

        return $organization->refresh();
    }

    public function findByJoinCode(string $code): ?Organization
    {
        $code = strtoupper(preg_replace('/[^A-Z0-9]/i', '', trim($code)) ?? '');

        if ($code === '') {
            return null;
        }

        return Organization::query()
            ->where('join_code', $code)
            ->where('status', 'active')
            ->where(function ($query): void {
                $query->whereNull('join_code_expires_at')
                    ->orWhere('join_code_expires_at', '>', now());
            })
            ->first();
    }

    /**
     * @return bool false when the person already manages the school and has nothing to ask
     */
    public function requestToJoin(Organization $organization, User $user): bool
    {
        return DB::transaction(function () use ($organization, $user): bool {
            $school = Organization::query()->whereKey($organization->getKey())->lockForUpdate()->first();

            if (! $school instanceof Organization || $school->status !== 'active') {
                throw ValidationException::withMessages(['join_code' => __('organization.errors.join_code_invalid')]);
            }

            $request = OrganizationJoinRequest::query()
                ->where('organization_id', $school->getKey())
                ->where('user_id', $user->getKey())
                ->lockForUpdate()
                ->first();

            // A manager of this school has nothing to request, and queuing one exposes their
            // membership row to the rejection path's cleanup.
            if ($this->memberFor($school, $user)?->managesOrganization() === true) {
                return false;
            }

            if ($request?->status === OrganizationJoinRequest::STATUS_PENDING) {
                return true;
            }

            $askAgainAt = $request?->status === OrganizationJoinRequest::STATUS_REJECTED
                ? ($request->decided_at ?? $request->updated_at)?->copy()->addHours(self::HOURS_AFTER_REFUSAL)
                : null;

            if ($askAgainAt?->isFuture() === true) {
                throw ValidationException::withMessages(['join_code' => __('organization.errors.join_refused_recently', [
                    'date' => $askAgainAt->format('d.m.Y H:i'),
                ])]);
            }

            // No membership row until the request is approved: `OrganizationPolicy::view`
            // grants on row existence, so creating one here hands the school console to
            // anyone who guessed the code, and a rejection would not take it back.
            ($request ?? new OrganizationJoinRequest([
                'organization_id' => $school->getKey(),
                'user_id' => $user->getKey(),
            ]))->fill([
                'status' => OrganizationJoinRequest::STATUS_PENDING,
                'decided_by_user_id' => null,
                'decided_at' => null,
            ])->save();

            foreach ($this->notifications->managers($school) as $admin) {
                $this->notifications->joinRequested($admin, $school, $user);
            }

            return true;
        }, 3);
    }

    /**
     * @throws SeatConflictException
     */
    public function decideJoinRequest(OrganizationJoinRequest $joinRequest, User $actor, bool $approve, ?int $version): void
    {
        DB::transaction(function () use ($joinRequest, $actor, $approve, $version): void {
            [$organization] = $approve
                ? $this->capacity->lockForAdmission((int) $joinRequest->organization_id)
                : $this->capacity->lockSchoolAndLicence((int) $joinRequest->organization_id);
            abort_unless($organization instanceof Organization, 404);
            Gate::forUser($actor)->authorize('manage', $organization);

            $userId = (int) $joinRequest->user_id;
            $open = $this->invites->lockOpenAround((int) $organization->getKey(), $userId);
            $request = OrganizationJoinRequest::query()->whereKey($joinRequest->getKey())->lockForUpdate()->firstOrFail();

            abort_unless($request->status === OrganizationJoinRequest::STATUS_PENDING, 404);

            $isShownRequest = $version === null
                ? $request->created_at !== null && $request->updated_at?->equalTo($request->created_at) === true
                : $request->updated_at?->getTimestamp() === $version;

            if (! $isShownRequest) {
                throw ValidationException::withMessages(['decision' => __('organization.errors.page_outdated')]);
            }

            $request->forceFill([
                'status' => $approve ? OrganizationJoinRequest::STATUS_APPROVED : OrganizationJoinRequest::STATUS_REJECTED,
                'decided_by_user_id' => $actor->getKey(),
                'decided_at' => now(),
            ])->save();

            $approve
                ? $this->seatRequester($organization, $userId, $open, $actor)
                : $this->refuseRequester($organization, $userId, $actor);
        }, 3);
    }

    /**
     * @param  Collection<int, OrganizationInvite>  $open
     */
    private function seatRequester(Organization $organization, int $userId, Collection $open, User $actor): void
    {
        $this->invites->withdrawTeacherInvites($userId, $open, $actor);

        $member = OrganizationMember::query()->firstOrCreate(
            [
                'organization_id' => $organization->getKey(),
                'user_id' => $userId,
            ],
            [
                'role' => OrganizationRole::Teacher->value,
                'seat_status' => SeatStatus::Removed->value,
                'joined_via' => 'join_code',
            ],
        );

        $this->seats->activate($member, countPromised: true);
    }

    private function refuseRequester(Organization $organization, int $userId, User $actor): void
    {
        // `OrganizationPolicy::view` grants on row existence, so the seatless row
        // goes; a release that carries a rejoin cooldown or a suspension predates the
        // request and stays, or the rejection would reset it and the mirror's bucket.
        OrganizationMember::query()
            ->where('organization_id', $organization->getKey())
            ->where('user_id', $userId)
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

        $requester = User::query()->find($userId);

        if ($requester instanceof User) {
            $this->notifications->joinRefused($requester, $organization, $actor);
        }
    }

    public function memberFor(Organization $organization, User|int $user): ?OrganizationMember
    {
        return OrganizationMember::query()
            ->where('organization_id', $organization->getKey())
            ->where('user_id', $user instanceof User ? $user->getKey() : $user)
            ->first();
    }

    private function generateJoinCode(): string
    {
        $alphabet = self::JOIN_CODE_ALPHABET;
        $code = '';

        for ($i = 0; $i < 8; $i++) {
            $code .= $alphabet[random_int(0, strlen($alphabet) - 1)];
        }

        return $code;
    }

    private function uniqueSlug(string $name): string
    {
        $base = Str::slug($name) ?: 'org';
        $base = mb_substr($base, 0, 160);
        $slug = $base;
        $suffix = 1;

        while (Organization::withTrashed()->where('slug', $slug)->exists()) {
            $slug = mb_substr($base, 0, 160 - strlen((string) $suffix) - 1).'-'.$suffix;
            $suffix++;
        }

        return $slug;
    }

    private function normalizeType(mixed $type): string
    {
        $type = strtolower(trim((string) $type));
        $allowed = (array) config('organizations.types', []);

        return \in_array($type, $allowed, true) ? $type : 'school';
    }

    private function intOrNull(mixed $value): ?int
    {
        return $value === null || $value === '' ? null : max(0, (int) $value);
    }

    private function textOrNull(mixed $value, int $length): ?string
    {
        $value = trim((string) $value);

        return $value === '' ? null : mb_substr($value, 0, $length);
    }
}
