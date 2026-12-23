<?php

namespace App\Services\Organizations;

use App\Enums\OrganizationRole;
use App\Enums\SeatStatus;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\OrganizationMember;
use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class OrganizationService
{
    /**
     * Ambiguous glyphs are excluded so a code read aloud in a staff room cannot be
     * mistyped as a different, valid code.
     */
    private const JOIN_CODE_ALPHABET = 'ABCDEFGHJKLMNPQRSTUVWXYZ23456789';

    public function __construct(
        private readonly OrganizationAddressResolver $addresses,
        private readonly OrganizationAuditService $audit,
        private readonly InviteService $invites,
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
            $this->revokePendingAdminInvites($organization);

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
        });

        $this->audit->record($organization, 'organization.owner_transferred', null, $ownerId, [
            'previous_owner_user_id' => $previousOwnerId,
        ]);
    }

    private function revokePendingAdminInvites(Organization $organization): void
    {
        OrganizationInvite::query()
            ->where('organization_id', $organization->getKey())
            ->where('status', OrganizationInvite::STATUS_PENDING)
            ->where('role', OrganizationRole::Admin->value)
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
