<?php

namespace App\Services\Organizations;

use App\Enums\OrganizationRole;
use App\Enums\SeatStatus;
use App\Exceptions\Organizations\SeatConflictException;
use App\Jobs\CheckEmailDomainJob;
use App\Jobs\SendOrganizationInviteEmailJob;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\OrganizationJoinRequest;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\User;
use App\Support\Localization;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class InviteService
{
    public function __construct(
        private readonly OrganizationAuditService $audit,
        private readonly SeatCapacityService $capacity,
    ) {}

    /**
     * The raw token exists only inside the returned array and the e-mail link; the
     * database keeps its SHA-256 digest, like a password reset.
     *
     * @param  array<int, string>  $emails
     * @return array<int, array{invite: OrganizationInvite, token: string}>
     */
    public function issue(Organization $organization, array $emails, OrganizationRole $role, User $actor): array
    {
        $ttlDays = max(1, (int) config('organizations.invite_ttl_days', 14));
        $issued = [];

        foreach ($this->normalizeEmails($emails) as $email) {
            $token = Str::random(48);

            $invite = DB::transaction(function () use ($organization, $email, $role, $actor, $token, $ttlDays): OrganizationInvite {
                $outstanding = OrganizationInvite::query()
                    ->where('organization_id', $organization->getKey())
                    ->where('email', $email)
                    ->where('status', OrganizationInvite::STATUS_PENDING)
                    ->pluck('id');

                // By primary key, so the write locks this address's rows only, never the
                // organization's pending range a concurrent redemption sits in (DB-04).
                OrganizationInvite::query()
                    ->whereKey($outstanding)
                    ->where('status', OrganizationInvite::STATUS_PENDING)
                    ->update(['status' => OrganizationInvite::STATUS_REVOKED]);

                return OrganizationInvite::query()->create([
                    'organization_id' => $organization->getKey(),
                    'email' => $email,
                    'token_hash' => hash('sha256', $token),
                    'role' => $role->value,
                    'status' => OrganizationInvite::STATUS_PENDING,
                    'invited_by_user_id' => $actor->getKey(),
                    'expires_at' => now()->addDays($ttlDays),
                ]);
            });

            $this->audit->record($organization, 'invite.issued', (int) $actor->getKey(), null, [
                'invite_id' => (int) $invite->getKey(),
            ]);

            CheckEmailDomainJob::dispatchFor((string) $invite->email);
            SendOrganizationInviteEmailJob::dispatch((int) $invite->getKey(), $token, app()->getLocale())->afterCommit();

            $issued[] = ['invite' => $invite, 'token' => $token];
        }

        return $issued;
    }

    /**
     * The right of the sender, the capacity check and the batch it admits run under the
     * school row, then the licence, so of two acts for the last seat one succeeds.
     *
     * @param  array<int, string>  $emails
     * @return array<int, array{invite: OrganizationInvite, token: string}>|null null when the batch does not fit
     *
     * @throws SeatConflictException when the licence is no longer usable
     * @throws AuthorizationException when the sender may no longer give this role
     */
    public function issueWithinSeats(
        Organization $organization,
        OrganizationSubscription $licence,
        array $emails,
        OrganizationRole $role,
        User $actor,
    ): ?array {
        return DB::transaction(function () use ($organization, $licence, $emails, $role, $actor): ?array {
            [$school, $locked] = $this->capacity->lockSchoolAndLicence((int) $organization->getKey());

            if (! $school instanceof Organization
                || $school->isSuspended()
                || ! $locked instanceof OrganizationSubscription
                || (int) $locked->getKey() !== (int) $licence->getKey()
                || ! $locked->isUsable()) {
                throw SeatConflictException::of(SeatConflictException::LICENCE_INACTIVE);
            }

            if (! $this->mayGive($school, $role, (int) $actor->getKey())) {
                throw new AuthorizationException;
            }

            if (! $this->fitsAvailableSeats($school, $locked, $emails)) {
                return null;
            }

            return $this->issue($school, $emails, $role, $actor);
        }, 3);
    }

    /**
     * @param  array<int, string>  $emails
     */
    public function fitsAvailableSeats(Organization $organization, OrganizationSubscription $licence, array $emails): bool
    {
        return (int) $licence->organization_id === (int) $organization->getKey()
            && $this->capacity->fitsInvites($licence, $this->normalizeEmails($emails));
    }

    public function mayGive(Organization $organization, OrganizationRole $role, ?int $giverId): bool
    {
        if ($giverId === null || $organization->isClosed()) {
            return false;
        }

        if ($role === OrganizationRole::Admin) {
            return (int) $organization->owner_user_id === $giverId;
        }

        return OrganizationMember::query()
            ->where('organization_id', $organization->getKey())
            ->where('user_id', $giverId)
            ->whereIn('role', OrganizationRole::managerValues())
            ->exists();
    }

    public function isOpenFor(OrganizationInvite $invite): bool
    {
        $organization = $invite->organization;

        return $invite->isRedeemable()
            && $organization instanceof Organization
            && $this->mayGive($organization, OrganizationRole::normalize($invite->role), $invite->invited_by_user_id);
    }

    public function findByToken(string $token): ?OrganizationInvite
    {
        $token = trim($token);

        if ($token === '') {
            return null;
        }

        return OrganizationInvite::query()
            ->where('token_hash', hash('sha256', $token))
            ->first();
    }

    /**
     * The invite grants membership; the seat itself is taken by SeatService, which is
     * where the seat-conflict rules live. Accepting closes the open request of the same
     * person for this school without a letter.
     */
    public function accept(OrganizationInvite $invite, User $user): OrganizationMember
    {
        return DB::transaction(function () use ($invite, $user): OrganizationMember {
            [$organization] = $this->capacity->lockSchoolAndLicence((int) $invite->organization_id);

            $locked = OrganizationInvite::query()
                ->whereKey($invite->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $request = OrganizationJoinRequest::query()
                ->where('organization_id', $locked->organization_id)
                ->where('user_id', $user->getKey())
                ->lockForUpdate()
                ->first();

            abort_unless($organization instanceof Organization && $this->isOpenFor($locked->setRelation('organization', $organization)), 404);

            $user = User::query()->whereKey($user->getKey())->firstOrFail();

            // The address check belongs beside the redeemability check, not only at the one
            // caller that happens to make it today: a forwarded link is a valid token held
            // by the wrong person, and an `admin` invite would hand them the school.
            abort_unless($locked->addressedTo($user), 403, __('organization.errors.invite_email_mismatch'));

            $member = OrganizationMember::query()
                ->where('organization_id', $locked->organization_id)
                ->where('user_id', $user->getKey())
                ->lockForUpdate()
                ->first();

            if (! $member instanceof OrganizationMember) {
                $member = new OrganizationMember([
                    'organization_id' => $locked->organization_id,
                    'user_id' => $user->getKey(),
                    'role' => OrganizationRole::normalize($locked->role)->value,
                    'seat_status' => SeatStatus::Removed->value,
                    'joined_via' => 'invite',
                    'invited_by_user_id' => $locked->invited_by_user_id,
                ]);
                $member->save();
            } else {
                // An admin-role invite is owner-gated at issue time, so accepting it
                // applies the promotion to an existing teacher; an invite never
                // demotes, and the owner row is never touched.
                $invitedRole = OrganizationRole::normalize($locked->role);
                $currentRole = OrganizationRole::normalize($member->role);

                if ($invitedRole === OrganizationRole::Admin && $currentRole === OrganizationRole::Teacher) {
                    $member->fill(['role' => $invitedRole->value])->save();

                    $this->audit->record($locked->organization_id, 'member.role_promoted', $locked->invited_by_user_id, (int) $user->getKey(), [
                        'invite_id' => (int) $locked->getKey(),
                        'from' => $currentRole->value,
                        'to' => $invitedRole->value,
                    ]);
                }
            }

            $locked->forceFill([
                'status' => OrganizationInvite::STATUS_ACCEPTED,
                'accepted_by_user_id' => $user->getKey(),
                'accepted_at' => now(),
            ])->save();

            if ($request?->status === OrganizationJoinRequest::STATUS_PENDING) {
                $request->forceFill([
                    'status' => OrganizationJoinRequest::STATUS_WITHDRAWN,
                    'decided_at' => now(),
                ])->save();
            }

            $this->audit->record($locked->organization_id, 'invite.accepted', (int) $user->getKey(), (int) $user->getKey(), [
                'invite_id' => (int) $locked->getKey(),
            ]);

            return $member->refresh();
        });
    }

    public function revoke(OrganizationInvite $invite, ?User $actor): OrganizationInvite
    {
        DB::transaction(function () use ($invite, $actor): void {
            $this->capacity->lockSchoolAndLicence((int) $invite->organization_id);

            $locked = OrganizationInvite::query()
                ->whereKey($invite->getKey())
                ->lockForUpdate()
                ->first();

            if ($locked instanceof OrganizationInvite && $locked->status === OrganizationInvite::STATUS_PENDING) {
                $this->withdraw(collect([$locked]), $actor);
            }
        }, 3);

        return $invite->refresh();
    }

    public function expireStale(): int
    {
        $stale = OrganizationInvite::query()
            ->where('status', OrganizationInvite::STATUS_PENDING)
            ->where('expires_at', '<', now());

        // One row at a time by its id: a sweep over the status takes rows a licence act
        // already waits for, in another order.
        return (int) (clone $stale)
            ->select('id')
            ->lazyById(100)
            ->sum(fn (OrganizationInvite $invite): int => (clone $stale)
                ->whereKey($invite->getKey())
                ->update(['status' => OrganizationInvite::STATUS_EXPIRED]));
    }

    public function acceptUrl(string $token, ?string $locale = null): string
    {
        return Localization::appAbsoluteUrl(
            Localization::path('/organizations/join/'.$token, $locale),
        );
    }

    /**
     * @return Collection<int, OrganizationInvite>
     */
    public function lockOpenAround(int $organizationId, int $userId): Collection
    {
        $email = $this->addressOf($userId);

        return OrganizationInvite::query()
            ->where('organization_id', $organizationId)
            ->where('status', OrganizationInvite::STATUS_PENDING)
            ->where(fn ($touching) => $touching
                ->where('invited_by_user_id', $userId)
                ->when($email !== '', fn ($own) => $own->orWhere('email', $email)))
            ->orderBy('id')
            ->lockForUpdate()
            ->get()
            ->toBase();
    }

    /**
     * @param  Collection<int, OrganizationInvite>  $open
     */
    public function withdrawAfterLoss(Organization $organization, OrganizationMember $member, Collection $open, ?User $actor): void
    {
        $userId = (int) $member->user_id;
        $email = $this->addressOf($userId);

        $this->withdraw($open->filter(fn (OrganizationInvite $invite): bool => ($email !== '' && strcasecmp((string) $invite->email, $email) === 0)
            || ! $this->mayGive($organization, OrganizationRole::normalize($invite->role), $userId)), $actor);
    }

    /**
     * @param  Collection<int, OrganizationInvite>  $open
     */
    public function withdrawTeacherInvites(int $userId, Collection $open, ?User $actor): void
    {
        $email = $this->addressOf($userId);

        $this->withdraw($open->filter(fn (OrganizationInvite $invite): bool => $email !== ''
            && strcasecmp((string) $invite->email, $email) === 0
            && OrganizationRole::normalize($invite->role) === OrganizationRole::Teacher), $actor);
    }

    /**
     * Every invitation is tried before the first failure is thrown.
     */
    public function withdrawAddress(string $email): void
    {
        $failure = null;

        foreach ($this->openForAddress($email) as $invite) {
            try {
                $this->revoke($invite, null);
            } catch (Throwable $exception) {
                $failure ??= $exception;
            }
        }

        if ($failure !== null) {
            throw $failure;
        }
    }

    /**
     * @return array<int, int>
     */
    public function schoolsInviting(string $email): array
    {
        return $this->openForAddress($email)->pluck('organization_id')->unique()->values()->all();
    }

    /**
     * @return Collection<int, OrganizationInvite>
     */
    private function openForAddress(string $email): Collection
    {
        $email = strtolower(trim($email));

        return $email === '' ? collect() : OrganizationInvite::query()
            ->where('email', $email)
            ->where('status', OrganizationInvite::STATUS_PENDING)
            ->orderBy('organization_id')
            ->get()
            ->toBase();
    }

    /**
     * @param  Collection<int, OrganizationInvite>  $invites
     */
    private function withdraw(Collection $invites, ?User $actor): void
    {
        $invites->each(function (OrganizationInvite $invite) use ($actor): void {
            $invite->forceFill(['status' => OrganizationInvite::STATUS_REVOKED])->save();

            $this->audit->record((int) $invite->organization_id, 'invite.revoked', $actor instanceof User ? (int) $actor->getKey() : null, null, [
                'invite_id' => (int) $invite->getKey(),
            ]);
        });
    }

    private function addressOf(int $userId): string
    {
        return strtolower(trim((string) User::query()->whereKey($userId)->value('email')));
    }

    /**
     * @param  array<int, string>  $emails
     * @return array<int, string>
     */
    private function normalizeEmails(array $emails): array
    {
        return collect($emails)
            ->map(fn (mixed $email): string => strtolower(trim((string) $email)))
            ->filter(fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false)
            ->unique()
            ->values()
            ->all();
    }
}
