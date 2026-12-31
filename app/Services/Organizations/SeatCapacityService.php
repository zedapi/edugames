<?php

namespace App\Services\Organizations;

use App\Support\EmailAddress;
use App\Enums\SeatStatus;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\User;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class SeatCapacityService
{
    public function __construct(
        private readonly OrganizationAuditService $audit,
        private readonly OrganizationNotificationService $notifications,
    ) {}

    /**
     * @return array{paid: int, used: int, reserved: int, free: int, excess: int}
     */
    public function numbers(?OrganizationSubscription $licence): array
    {
        if (! $licence instanceof OrganizationSubscription || ! $licence->isUsable()) {
            return ['paid' => 0, 'used' => 0, 'reserved' => 0, 'free' => 0, 'excess' => 0];
        }

        $paid = (int) $licence->seats_paid;
        $used = (int) $licence->seats_used;
        $reserved = $this->reservations((int) $licence->organization_id)->count();
        $balance = $paid - $used - $reserved;

        return [
            'paid' => $paid,
            'used' => $used,
            'reserved' => $reserved,
            'free' => max(0, $balance),
            'excess' => max(0, -$balance),
        ];
    }

    /**
     * @param  array<int, string>  $emails
     */
    public function fitsInvites(OrganizationSubscription $licence, array $emails): bool
    {
        $organizationId = (int) $licence->organization_id;

        $added = collect($emails)
            ->map(fn (string $email): string => strtolower(trim($email)))
            ->unique()
            ->diff($this->reservations($organizationId)->keys())
            ->diff($this->seatedAddresses($organizationId))
            ->count();

        return $added === 0
            ? $licence->isUsable()
            : $added <= $this->numbers($licence)['free'];
    }

    public function fitsSeat(OrganizationSubscription $licence, OrganizationMember $member): bool
    {
        if (! $licence->isUsable()) {
            return false;
        }

        if ($member->consumesSeat()) {
            return true;
        }

        $email = strtolower(trim((string) User::query()->whereKey($member->user_id)->value('email')));
        $promised = $this->reservations((int) $licence->organization_id)->except([$email])->count();

        return (int) $licence->seats_used + $promised + 1 <= (int) $licence->seats_paid;
    }

    /**
     * @return array<int, OrganizationInvite>
     */
    public function withdrawBeyondCapacity(OrganizationSubscription $licence): array
    {
        return DB::transaction(function () use ($licence): array {
            if (! $licence->isUsable()) {
                return [];
            }

            $reservations = $this->reservations((int) $licence->organization_id, lock: true);
            $excess = (int) $licence->seats_used + $reservations->count() - (int) $licence->seats_paid;

            $withdrawn = $reservations
                ->take(max(0, $excess))
                ->flatten(1)
                ->each(function (OrganizationInvite $invite): void {
                    $invite->forceFill(['status' => OrganizationInvite::STATUS_REVOKED])->save();

                    $this->audit->record((int) $invite->organization_id, 'invite.revoked', null, null, [
                        'invite_id' => (int) $invite->getKey(),
                        'reason' => 'over_capacity',
                    ]);
                })
                ->values()
                ->all();

            if ($withdrawn !== []) {
                DB::afterCommit(fn () => $this->tellHeads((int) $licence->organization_id, $withdrawn));
            }

            return $withdrawn;
        });
    }

    /**
     * @return array{0: Organization|null, 1: OrganizationSubscription|null}
     */
    public function lockSchoolAndLicence(int $organizationId): array
    {
        $organization = Organization::query()->whereKey($organizationId)->lockForUpdate()->first();

        $licence = OrganizationSubscription::query()
            ->where('organization_id', $organizationId)
            ->orderByRaw('CASE WHEN active_organization_id IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        return [$organization, $licence];
    }

    /**
     * The lock every act that admits a person starts with: the seats it counts are those of
     * the term running now, not those the hourly job last wrote.
     *
     * @return array{0: Organization|null, 1: OrganizationSubscription|null}
     */
    public function lockForAdmission(int $organizationId): array
    {
        [$organization, $licence] = $this->lockSchoolAndLicence($organizationId);

        if ($licence !== null) {
            app(OrganizationLicenceService::class)->catchUp($licence);
        }

        return [$organization, $licence];
    }

    /**
     * @return Collection<lowercase-string, Collection<int, OrganizationInvite>>
     */
    private function reservations(int $organizationId, bool $lock = false): Collection
    {
        $open = OrganizationInvite::query()
            ->where('organization_id', $organizationId)
            ->where('status', OrganizationInvite::STATUS_PENDING)
            ->where('expires_at', '>', now())
            ->whereNotNull('email')
            ->orderByDesc('created_at')
            ->orderByDesc('id')
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->get()
            ->toBase()
            ->groupBy(fn (OrganizationInvite $invite): string => strtolower(trim((string) $invite->email)));

        return $open->isEmpty()
            ? $open
            : $open->except($this->seatedAddresses($organizationId, $lock));
    }

    /**
     * @return array<int, lowercase-string>
     */
    private function seatedAddresses(int $organizationId, bool $lock = false): array
    {
        $seated = OrganizationMember::query()
            ->where('organization_id', $organizationId)
            ->whereIn('seat_status', SeatStatus::seatConsumingValues());

        // A lock on the outer query does not reach a subquery, so the seats are read first.
        return User::query()
            ->whereIn('id', $lock ? $seated->orderBy('id')->lockForUpdate()->pluck('user_id') : $seated->select('user_id'))
            ->whereNotNull('email')
            ->when($lock, fn ($query) => $query->orderBy('id')->lockForUpdate())
            ->pluck('email')
            ->map(fn (mixed $email): string => strtolower(trim((string) $email)))
            ->values()
            ->all();
    }

    /**
     * @param  array<int, OrganizationInvite>  $withdrawn
     */
    private function tellHeads(int $organizationId, array $withdrawn): void
    {
        $organization = Organization::query()->find($organizationId);

        if (! $organization instanceof Organization) {
            return;
        }

        $addresses = collect($withdrawn)
            ->map(fn (OrganizationInvite $invite): string => (string) $invite->email)
            ->unique()
            ->map(EmailAddress::mask(...))
            ->implode(', ');

        foreach ($this->notifications->managers($organization) as $manager) {
            $this->notifications->invitesWithdrawn($manager, $organization, $addresses);
        }
    }
}
