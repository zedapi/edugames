<?php

namespace App\Services\Organizations;

use App\Enums\OrganizationRole;
use App\Enums\SeatStatus;
use App\Exceptions\Organizations\SeatConflictException;
use App\Jobs\CheckEmailDomainJob;
use App\Jobs\SendOrganizationInviteEmailJob;
use App\Models\Organization;
use App\Models\OrganizationInvite;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\User;
use App\Support\Localization;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class InviteService
{
    public function __construct(
        private readonly OrganizationAuditService $audit,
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
     * The capacity check and the batch it admits run under the organization row, then the
     * licence. Every `seats_used` writer and every redemption takes the licence, so neither the
     * seat count nor a pending → accepted flip can commit between the two reads at any isolation
     * level (ARCH-06, DB-01); the licence is re-validated under its lock (CR-01). No invite range
     * is locked ahead of the licence: `OrganizationLicenceService::expire()` takes the licence
     * before invites, and the reverse order would deadlock with it (DB-02). Two cycles remain,
     * and this side retries both (DB-04, QA-02): re-inviting an address whose invite is being
     * redeemed or removed at that moment, and any licence-first transaction for this
     * organization that then writes an audit row, an invite status or a member row, because
     * each of those writes takes a shared lock on the organization row held here.
     *
     * @param  array<int, string>  $emails
     * @return array<int, array{invite: OrganizationInvite, token: string}>|null null when the batch does not fit
     *
     * @throws SeatConflictException when the licence is no longer usable
     */
    public function issueWithinSeats(
        Organization $organization,
        OrganizationSubscription $licence,
        array $emails,
        OrganizationRole $role,
        User $actor,
    ): ?array {
        return DB::transaction(function () use ($organization, $licence, $emails, $role, $actor): ?array {
            Organization::query()->whereKey($organization->getKey())->lockForUpdate()->firstOrFail();

            $locked = OrganizationSubscription::query()->whereKey($licence->getKey())->lockForUpdate()->first();

            if (! $locked instanceof OrganizationSubscription
                || (int) $locked->organization_id !== (int) $organization->getKey()
                || ! $locked->isUsable()) {
                throw SeatConflictException::of(SeatConflictException::LICENCE_INACTIVE);
            }

            if (! $this->fitsAvailableSeats($organization, $locked, $emails)) {
                return null;
            }

            return $this->issue($organization, $emails, $role, $actor);
        }, 3);
    }

    /**
     * A pending invite holds no seat of its own, so a capacity check against
     * `seatsAvailable()` alone lets batch after batch be issued against the same free
     * seat and every redemption after the first fail at `activate()`. Addresses in this
     * batch are excluded because `issue()` revokes their outstanding invite.
     *
     * @param  array<int, string>  $emails
     */
    public function fitsAvailableSeats(Organization $organization, OrganizationSubscription $licence, array $emails): bool
    {
        $requested = $this->normalizeEmails($emails);

        $pending = OrganizationInvite::query()
            ->where('organization_id', $organization->getKey())
            ->where('status', OrganizationInvite::STATUS_PENDING)
            ->where('expires_at', '>', now())
            ->whereNotIn('email', $requested === [] ? [''] : $requested)
            ->count();

        return count($requested) + $pending <= $licence->seatsAvailable();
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
     * where the licence lock and the seat-conflict rules live.
     */
    public function accept(OrganizationInvite $invite, User $user): OrganizationMember
    {
        return DB::transaction(function () use ($invite, $user): OrganizationMember {
            $locked = OrganizationInvite::query()
                ->whereKey($invite->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            abort_unless($locked->isRedeemable(), 404);

            // The address check belongs beside the redeemability check, not only at the one
            // caller that happens to make it today: a forwarded link is a valid token held
            // by the wrong person, and an `admin` invite would hand them the school.
            abort_unless($locked->addressedTo($user), 403, __('organization.errors.invite_email_mismatch'));

            $member = OrganizationMember::query()->firstOrNew([
                'organization_id' => $locked->organization_id,
                'user_id' => $user->getKey(),
            ]);

            if (! $member->exists) {
                $member->fill([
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

            $this->audit->record($locked->organization_id, 'invite.accepted', (int) $user->getKey(), (int) $user->getKey(), [
                'invite_id' => (int) $locked->getKey(),
            ]);

            return $member->refresh();
        });
    }

    public function revoke(OrganizationInvite $invite, ?User $actor): OrganizationInvite
    {
        DB::transaction(function () use ($invite, $actor): void {
            $locked = OrganizationInvite::query()
                ->whereKey($invite->getKey())
                ->lockForUpdate()
                ->first();

            if (! $locked instanceof OrganizationInvite || $locked->status !== OrganizationInvite::STATUS_PENDING) {
                return;
            }

            $locked->forceFill(['status' => OrganizationInvite::STATUS_REVOKED])->save();

            $this->audit->record($locked->organization_id, 'invite.revoked', $actor?->getKey() !== null ? (int) $actor->getKey() : null, null, [
                'invite_id' => (int) $locked->getKey(),
            ]);
        });

        return $invite->refresh();
    }

    public function expireStale(): int
    {
        return OrganizationInvite::query()
            ->where('status', OrganizationInvite::STATUS_PENDING)
            ->where('expires_at', '<', now())
            ->update(['status' => OrganizationInvite::STATUS_EXPIRED]);
    }

    public function acceptUrl(string $token, ?string $locale = null): string
    {
        return Localization::appAbsoluteUrl(
            Localization::path('/organizations/join/'.$token, $locale),
        );
    }

    /**
     * Takes the invite lock before its caller takes the licence and member-row locks, the
     * invite → licence → member order `accept()` uses; `release()` locked them the other way
     * round, and the pair deadlocked. Two paths still take the licence first: a licence expiry
     * (through `release()`) and `issueWithinSeats()`, which holds the organization row, touches
     * only the re-invited address's invites and retries a deadlock (DB-04, QA-02).
     */
    public function lockPendingManagementInvites(OrganizationMember $member): void
    {
        $email = strtolower(trim((string) $member->user?->email));

        if ($email === '') {
            return;
        }

        OrganizationInvite::query()
            ->where('organization_id', $member->organization_id)
            ->where('email', $email)
            ->where('status', OrganizationInvite::STATUS_PENDING)
            ->where('role', OrganizationRole::Admin->value)
            ->lockForUpdate()
            ->get();
    }

    /**
     * A role change is fresher intent than any invite that predates it, so when a
     * member is set back to teacher, a pending admin invite for their address is
     * revoked rather than left to re-promote them on accept. The actor is null
     * when the demote comes from a seat lifecycle sweep rather than a person.
     */
    public function revokeOutrankedBy(OrganizationMember $member, ?User $actor): void
    {
        if (OrganizationRole::normalize($member->role) !== OrganizationRole::Teacher) {
            return;
        }

        $email = strtolower(trim((string) $member->user?->email));

        if ($email === '') {
            return;
        }

        // Locked in the same order `accept()` takes them — invite before member row.
        // Reading them unlocked here let a removal and a redemption acquire the two rows
        // in opposite orders and deadlock, and the loser of that race is a 500.
        OrganizationInvite::query()
            ->where('organization_id', $member->organization_id)
            ->where('email', $email)
            ->where('status', OrganizationInvite::STATUS_PENDING)
            ->where('role', OrganizationRole::Admin->value)
            ->lockForUpdate()
            ->get()
            ->each(function (OrganizationInvite $invite) use ($actor): void {
                $this->revoke($invite, $actor);
            });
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
