<?php

namespace App\Services\Organizations;

use App\Enums\OrganizationRole;
use App\Enums\SeatStatus;
use App\Enums\SubscriptionStatus;
use App\Exceptions\Organizations\SeatConflictException;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

/**
 * Owns the mirror: an active seat is an ordinary `subscriptions` row with
 * `source = 'organization'`, so every entitlement gate keeps reading
 * `user->activeSubscription` unchanged.
 */
class SeatService
{
    public const SOURCE = 'organization';

    /**
     * Marks a personal subscription stood down for the duration of a seat, so the
     * unused remainder can be handed back when the seat ends.
     */
    public const PERSONAL_PAUSED_REASON = 'organization_seat_active';

    /** @var array<int, Organization|null> */
    private array $organizations = [];

    public function __construct(
        private readonly FreeSubscriptionService $freeSubscriptions,
        private readonly OrganizationAuditService $audit,
        private readonly OrganizationNotificationService $notifications,
        private readonly OrganizationAbuseService $abuse,
        private readonly InviteService $invites,
    ) {}

    /**
     * @throws SeatConflictException
     */
    public function activate(OrganizationMember $member, bool $forfeitPersonal = false, bool $ignoreCooldown = false, bool $resuming = false): OrganizationMember
    {
        $activated = DB::transaction(function () use ($member, $forfeitPersonal, $ignoreCooldown, $resuming): OrganizationMember {
            $licence = $this->lockLicence($member);
            $member = OrganizationMember::query()->whereKey($member->getKey())->lockForUpdate()->firstOrFail();

            // A suspended school takes no new seats. Live seats are left alone: ending
            // a teacher's entitlement mid-period is a licence decision, not a
            // moderation one, and `release()` is the path that does it.
            if (! $licence->isUsable() || $this->organizationIsSuspended($member)) {
                throw SeatConflictException::of(SeatConflictException::LICENCE_INACTIVE);
            }

            if (SeatStatus::normalize($member->seat_status) === SeatStatus::Suspended
                || (! $resuming && $member->expiredWhileSuspended())) {
                throw SeatConflictException::of(SeatConflictException::SEAT_SUSPENDED);
            }

            if ($member->consumesSeat() && $member->hasLiveSeat()) {
                return $member;
            }

            if (! $member->consumesSeat() && $licence->seats_used >= $licence->seats_paid) {
                throw SeatConflictException::of(SeatConflictException::NO_FREE_SEAT);
            }

            $this->assertUserHoldsNoOtherSeat($member);

            if (! $ignoreCooldown) {
                $this->assertCooldownPassed($member);
            }

            $user = User::query()->whereKey($member->user_id)->lockForUpdate()->firstOrFail();
            $paidPersonal = $this->livePersonalSubscriptions($user)
                ->first(fn (Subscription $personal): bool => $this->isPaidSubscription($personal));
            $reserving = ! $member->consumesSeat();

            if ($paidPersonal instanceof Subscription && ! $forfeitPersonal) {
                if (SeatStatus::normalize($member->seat_status) === SeatStatus::PendingPersonalExpiry) {
                    return $member;
                }

                $member->forceFill([
                    'seat_status' => SeatStatus::PendingPersonalExpiry->value,
                    'held_seat_user_id' => $member->user_id,
                    'seat_released_at' => null,
                    'seat_released_reason' => null,
                ])->save();

                if ($reserving) {
                    $licence->forceFill(['seats_used' => $licence->seats_used + 1])->save();
                }

                $this->audit->record($member->organization_id, 'seat.reserved', null, (int) $member->user_id, [
                    'member_id' => (int) $member->getKey(),
                ]);

                return $member->refresh();
            }

            $this->standDownPersonalSubscriptions($user);

            $subscription = $this->reviveOrCreateMirror($member, $licence);

            $member->forceFill([
                'seat_status' => SeatStatus::Active->value,
                'subscription_id' => $subscription->getKey(),
                'held_seat_user_id' => $member->user_id,
                'seat_activated_at' => now(),
                'seat_released_at' => null,
                'seat_released_reason' => null,
            ])->save();

            if ($reserving) {
                $licence->forceFill(['seats_used' => $licence->seats_used + 1])->save();
            }

            $user->unsetRelation('activeSubscription');

            $this->audit->record($member->organization_id, 'seat.activated', null, (int) $member->user_id, [
                'member_id' => (int) $member->getKey(),
                'subscription_id' => (int) $subscription->getKey(),
            ]);

            Log::info('organization.seat.activated', [
                'organization_id' => (int) $member->organization_id,
                'licence_id' => (int) $licence->getKey(),
                'seats_used' => (int) $licence->seats_used,
            ]);

            $this->notify($member, $user, 'activated');

            return $member->refresh();
        });

        // §6.6 reports rotation, it never blocks it, so the review runs after the seat
        // is committed and its outcome cannot fail the activation.
        $this->reviewReassignments($activated);

        return $activated;
    }

    private function reviewReassignments(OrganizationMember $member): void
    {
        if (SeatStatus::normalize($member->seat_status) !== SeatStatus::Active) {
            return;
        }

        $organization = Organization::query()->find($member->organization_id);
        $licence = $organization?->currentLicence();

        if (! $organization instanceof Organization || ! $licence instanceof OrganizationSubscription) {
            return;
        }

        $this->abuse->reviewSeatReassignments($organization, $licence);
    }

    public function release(OrganizationMember $member, string $reason): OrganizationMember
    {
        return DB::transaction(function () use ($member, $reason): OrganizationMember {
            // One lock order for every path that touches these three rows: invite,
            // then licence, then member. A redemption is one outer transaction taking
            // exactly that order, so acquiring the licence first here would leave a
            // removal waiting on the invite while the redemption waits on the licence.
            $this->invites->lockPendingManagementInvites($member->loadMissing('user'));
            $licence = $this->lockLicence($member, required: false);
            $member = OrganizationMember::query()->whereKey($member->getKey())->lockForUpdate()->firstOrFail();

            // Releasing the seat is not the same as revoking the role, and the two
            // are decided here rather than after the early return: a member whose
            // seat expired first would otherwise keep `admin` forever, because a
            // later removal no-ops on the seat check below.
            $this->revokeManagementRole($member, $reason);

            if (! $member->consumesSeat()) {
                return $reason === OrganizationMember::RELEASE_ADMIN_REMOVED && $member->expiredWhileSuspended()
                    ? $this->removeExpiredSuspendedSeat($member)
                    : $member;
            }

            if ($reason === OrganizationMember::RELEASE_LICENCE_EXPIRED
                && SeatStatus::normalize($member->seat_status) === SeatStatus::Suspended) {
                $reason = OrganizationMember::RELEASE_EXPIRED_WHILE_SUSPENDED;
            }

            $now = now();

            if ($member->subscription_id !== null) {
                Subscription::query()
                    ->whereKey($member->subscription_id)
                    ->update([
                        'status' => SubscriptionStatus::Cancelled->value,
                        'cancellation_reason' => 'organization_seat_'.$reason,
                        'cancelled_at' => $now,
                        'current_period_ends_at' => $now,
                        'ends_at' => $now,
                        'updated_at' => $now,
                    ]);
            }

            // The mirror id survives the release: a restore must find the same row,
            // otherwise the teacher is handed a second subscription and a fresh
            // feature_usages bucket on every expiry/restore cycle.
            $member->forceFill([
                'seat_status' => SeatStatus::Removed->value,
                'held_seat_user_id' => null,
                'seat_released_at' => $now,
                'seat_released_reason' => $reason,
            ])->save();

            if ($licence instanceof OrganizationSubscription) {
                $licence->forceFill(['seats_used' => max(0, $licence->seats_used - 1)])->save();
            }

            $user = User::query()->whereKey($member->user_id)->first();

            if ($user instanceof User) {
                // Hand back the personal plan the seat interrupted, then fall through
                // to the one-time grant for a teacher who arrived with no subscription
                // history at all. `ensure()` no-ops once either exists.
                $this->restorePausedPersonalSubscription($user);
                $this->freeSubscriptions->ensure($user);
            }

            $this->audit->record($member->organization_id, 'seat.released', null, (int) $member->user_id, [
                'member_id' => (int) $member->getKey(),
                'reason' => $reason,
            ]);

            Log::info('organization.seat.released', [
                'organization_id' => (int) $member->organization_id,
                'reason' => $reason,
            ]);

            if ($user instanceof User) {
                $this->notify($member, $user, 'removed');
            }

            return $member->refresh();
        });
    }

    private function removeExpiredSuspendedSeat(OrganizationMember $member): OrganizationMember
    {
        $member->forceFill([
            'seat_released_at' => now(),
            'seat_released_reason' => OrganizationMember::RELEASE_ADMIN_REMOVED,
        ])->save();

        $this->audit->record($member->organization_id, 'seat.released', null, (int) $member->user_id, [
            'member_id' => (int) $member->getKey(),
            'reason' => OrganizationMember::RELEASE_ADMIN_REMOVED,
        ]);

        Log::info('organization.seat.released', [
            'organization_id' => (int) $member->organization_id,
            'reason' => OrganizationMember::RELEASE_ADMIN_REMOVED,
        ]);

        return $member->refresh();
    }

    public function suspend(OrganizationMember $member): OrganizationMember
    {
        return DB::transaction(function () use ($member): OrganizationMember {
            $this->lockLicence($member, required: false);
            $member = OrganizationMember::query()->whereKey($member->getKey())->lockForUpdate()->firstOrFail();

            if (SeatStatus::normalize($member->seat_status) !== SeatStatus::Active) {
                return $member;
            }

            if ($member->subscription_id !== null) {
                // Period columns are left alone on purpose: feature_usages is keyed on
                // current_period_starts_at and resume must find the same anchor.
                Subscription::query()
                    ->whereKey($member->subscription_id)
                    ->update([
                        'status' => SubscriptionStatus::Cancelled->value,
                        'cancellation_reason' => 'organization_seat_suspended',
                        'cancelled_at' => now(),
                        'updated_at' => now(),
                    ]);
            }

            $member->forceFill([
                'seat_status' => SeatStatus::Suspended->value,
                'held_seat_user_id' => $member->user_id,
            ])->save();

            $user = User::query()->whereKey($member->user_id)->first();

            if ($user instanceof User) {
                // A suspension is reversible, but entitlement stops now, so the paused
                // personal plan comes back exactly as it does on a release. No free
                // grant here: the seat is still held, so a teacher who arrived without
                // one keeps it for the release instead of spending it on the pause.
                $this->restorePausedPersonalSubscription($user);
            }

            $this->audit->record($member->organization_id, 'seat.suspended', null, (int) $member->user_id, [
                'member_id' => (int) $member->getKey(),
            ]);

            Log::info('organization.seat.suspended', [
                'organization_id' => (int) $member->organization_id,
            ]);

            if ($user instanceof User) {
                $this->notify($member, $user, 'suspended');
            }

            return $member->refresh();
        });
    }

    public function resume(OrganizationMember $member): OrganizationMember
    {
        return DB::transaction(function () use ($member): OrganizationMember {
            $licence = $this->lockLicence($member);
            $member = OrganizationMember::query()->whereKey($member->getKey())->lockForUpdate()->firstOrFail();

            if ($member->expiredWhileSuspended()) {
                return $this->activate($member, resuming: true);
            }

            if (SeatStatus::normalize($member->seat_status) !== SeatStatus::Suspended) {
                return $member;
            }

            // Resuming re-arms the mirror subscription, so it hands back entitlement
            // exactly as `activate()` does and answers to the same suspension guard.
            if (! $licence->isUsable() || $this->organizationIsSuspended($member)) {
                throw SeatConflictException::of(SeatConflictException::LICENCE_INACTIVE);
            }

            $user = User::query()->whereKey($member->user_id)->lockForUpdate()->firstOrFail();

            $live = $this->livePersonalSubscriptions($user);

            if ($live->contains(fn (Subscription $personal): bool => $personal->renewsWithProvider())) {
                throw SeatConflictException::of(SeatConflictException::PROVIDER_RENEWING_MEMBER);
            }

            if ($live->contains(fn (Subscription $personal): bool => $this->isPaidSubscription($personal))) {
                $member->forceFill(['seat_status' => SeatStatus::PendingPersonalExpiry->value])->save();

                $this->audit->record($member->organization_id, 'seat.reserved', null, (int) $member->user_id, [
                    'member_id' => (int) $member->getKey(),
                ]);

                return $member->refresh();
            }

            $this->standDownPersonalSubscriptions($user, SeatConflictException::PROVIDER_RENEWING_MEMBER);

            $mirror = $this->reviveOrCreateMirror($member, $licence);

            $member->forceFill([
                'seat_status' => SeatStatus::Active->value,
                'subscription_id' => $mirror->getKey(),
                'held_seat_user_id' => $member->user_id,
            ])->save();

            $user->unsetRelation('activeSubscription');

            $this->audit->record($member->organization_id, 'seat.resumed', null, (int) $member->user_id, [
                'member_id' => (int) $member->getKey(),
            ]);

            return $member->refresh();
        });
    }

    /**
     * Promote reservations whose personal plan has run out. Called by the hourly
     * maintenance command and by the teacher's explicit forfeit action.
     */
    public function promoteExpiredReservations(int $limit = 200): int
    {
        $promoted = 0;

        OrganizationMember::query()
            ->with('user')
            ->where('seat_status', SeatStatus::PendingPersonalExpiry->value)
            ->orderBy('id')
            ->limit($limit)
            ->get()
            ->each(function (OrganizationMember $member) use (&$promoted): void {
                $user = $member->user;

                if (! $user instanceof User) {
                    return;
                }

                if ($this->personalSubscriptionsLiveOrQueued($user)->get()->contains(fn (Subscription $personal): bool => $this->isPaidSubscription($personal))) {
                    return;
                }

                try {
                    // Never forfeit from the sweep: a paid plan bought between the
                    // unlocked pre-check above and activate()'s lock must be reserved
                    // behind, not expired. Forfeiting stays the teacher's own action.
                    $activated = $this->activate($member, forfeitPersonal: false, ignoreCooldown: true);

                    if (SeatStatus::normalize($activated->seat_status) === SeatStatus::Active) {
                        $promoted++;
                    }
                } catch (SeatConflictException $exception) {
                    Log::warning('organization.seat.promote_failed', [
                        'organization_id' => (int) $member->organization_id,
                        'reason' => $exception->reason,
                    ]);
                }
            });

        return $promoted;
    }

    public function cooldownUntil(OrganizationMember $member): ?\Illuminate\Support\Carbon
    {
        // Anti-abuse targets seat rotation, never the school's own billing gap, so a
        // licence-expiry release is exempt (§6.6.1).
        if (! \in_array($member->seat_released_reason, [
            OrganizationMember::RELEASE_ADMIN_REMOVED,
            OrganizationMember::RELEASE_MEMBER_LEFT,
        ], true)) {
            return null;
        }

        if ($member->seat_released_at === null) {
            return null;
        }

        return $member->seat_released_at
            ->copy()
            ->addDays(max(0, (int) config('organizations.seat_rejoin_cooldown_days', 30)));
    }

    private function notify(OrganizationMember $member, User $target, string $event): void
    {
        $organization = $this->organization((int) $member->organization_id);

        if (! $organization instanceof Organization) {
            return;
        }

        $actor = auth()->user();
        $actor = $actor instanceof User && (int) $actor->getKey() !== (int) $target->getKey() ? $actor : null;

        match ($event) {
            'activated' => $this->notifications->seatActivated($target, $organization, $actor),
            'suspended' => $this->notifications->seatSuspended($target, $organization, $actor),
            default => $this->notifications->seatRemoved($target, $organization, $actor),
        };
    }

    /**
     * Read once per service instance: a licence expiry releases every seat in one loop
     * and every one of them names the same school.
     */
    private function organization(int $organizationId): ?Organization
    {
        if (! array_key_exists($organizationId, $this->organizations)) {
            $this->organizations[$organizationId] = Organization::query()->find($organizationId);
        }

        return $this->organizations[$organizationId];
    }

    private function assertCooldownPassed(OrganizationMember $member): void
    {
        $until = $this->cooldownUntil($member);

        if ($until !== null && $until->isFuture()) {
            throw SeatConflictException::of(SeatConflictException::REJOIN_COOLDOWN, [
                'date' => $until->format('d.m.Y'),
            ]);
        }
    }

    private function assertUserHoldsNoOtherSeat(OrganizationMember $member): void
    {
        $held = OrganizationMember::query()
            ->where('held_seat_user_id', $member->user_id)
            ->whereKeyNot($member->getKey())
            ->exists();

        if ($held) {
            throw SeatConflictException::of(SeatConflictException::ALREADY_SEATED);
        }
    }

    /**
     * A paid personal plan is forfeited outright — the teacher accepted losing the
     * remaining period. A free plan is only stood down: its period columns are left
     * alone so the unused remainder can be handed back when the seat ends. The
     * platform grants free once, so a teacher who spent a fortnight on a school seat
     * must not lose the rest of that single grant.
     */
    private function standDownPersonalSubscriptions(User $user, string $renewingReason = SeatConflictException::PROVIDER_RENEWING): void
    {
        $live = $this->livePersonalSubscriptions($user);

        // Ended only here, a plan the provider still renews would keep being charged there.
        if ($live->contains(fn (Subscription $personal): bool => $personal->renewsWithProvider())) {
            throw SeatConflictException::of($renewingReason);
        }

        $live->each(fn (Subscription $personal) => $this->standDownPersonalSubscription($personal));
    }

    /**
     * @return \Illuminate\Support\Collection<int, Subscription>
     */
    private function livePersonalSubscriptions(User $user): \Illuminate\Support\Collection
    {
        return $this->personalSubscriptionsLiveOrQueued($user)->lockForUpdate()->get();
    }

    /**
     * @return \Illuminate\Database\Eloquent\Builder<Subscription>
     */
    private function personalSubscriptionsLiveOrQueued(User $user): \Illuminate\Database\Eloquent\Builder
    {
        $now = now();

        return Subscription::query()
            ->with('plan:id,price_minor')
            ->where('user_id', $user->getKey())
            ->whereNull('organization_subscription_id')
            ->where(fn ($rows) => $rows->where(fn ($granting) => $granting->grantingAt($now))
                ->orWhere(fn ($queued) => $queued->heldOrQueuedAt($now)))
            ->orderBy('id');
    }

    private function standDownPersonalSubscription(Subscription $personal): void
    {
        if ($this->isPaidSubscription($personal)) {
            $start = $personal->current_period_starts_at;
            $attributes = [
                'status' => SubscriptionStatus::Expired->value,
                'current_period_ends_at' => now(),
                'ends_at' => now(),
                'auto_renew' => false,
                'payment_method_id' => null,
            ];

            if ($start !== null && $start->isFuture()) {
                $attributes['current_period_starts_at'] = now();

                if ($personal->starts_at?->equalTo($start)) {
                    $attributes['starts_at'] = now();
                }
            }

            $personal->forceFill($attributes)->save();

            return;
        }

        $personal->forceFill([
            'status' => SubscriptionStatus::Cancelled->value,
            'cancellation_reason' => self::PERSONAL_PAUSED_REASON,
            'cancelled_at' => now(),
            'auto_renew' => false,
            'payment_method_id' => null,
        ])->save();
    }

    /**
     * Give back what the seat interrupted. The period was never shortened, so a
     * window that elapsed while the seat was held stays elapsed: the grant resumes,
     * it is never rolled forward.
     */
    private function restorePausedPersonalSubscription(User $user): ?Subscription
    {
        $paused = Subscription::query()
            ->where('user_id', $user->getKey())
            ->whereNull('organization_subscription_id')
            ->where('cancellation_reason', self::PERSONAL_PAUSED_REASON)
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        if (! $paused instanceof Subscription) {
            return null;
        }

        $endsAt = $paused->current_period_ends_at ?: $paused->ends_at;

        if ($endsAt === null || $endsAt->isPast()) {
            return null;
        }

        $paused->forceFill([
            'status' => SubscriptionStatus::Active->value,
            'cancellation_reason' => null,
            'cancelled_at' => null,
            'cancel_at_period_end' => false,
        ])->save();

        $user->unsetRelation('activeSubscription');

        return $paused;
    }

    /**
     * A seat that already owns a mirror row keeps it. Creating a second row would
     * hand the teacher a fresh `feature_usages` bucket and turn suspend-then-resume
     * into a usage reset. The anchor only moves forward when the licence period
     * genuinely rolls over, so a restore after a real renewal gets the new period's
     * bucket exactly like the seats that were never released, while a restore after
     * an early renewal — which extends the live period rather than opening a new one
     * — rejoins the bucket it was already spending.
     */
    private function reviveOrCreateMirror(OrganizationMember $member, OrganizationSubscription $licence): Subscription
    {
        $mirror = $member->subscription_id === null
            ? null
            : Subscription::query()->whereKey($member->subscription_id)->lockForUpdate()->first();

        if (! $mirror instanceof Subscription) {
            return $this->mirrorFor($member, $licence);
        }

        $periodStart = $mirror->current_period_starts_at;
        $usageAnchor = $licence->usagePeriodAnchor();

        if ($usageAnchor !== null
            && ($periodStart === null || $periodStart->lessThan($usageAnchor))) {
            $periodStart = $usageAnchor;
        }

        $mirror->forceFill([
            'status' => SubscriptionStatus::Active->value,
            'plan_id' => $licence->plan_id,
            'organization_subscription_id' => $licence->getKey(),
            'cancellation_reason' => null,
            'cancelled_at' => null,
            'cancel_at_period_end' => false,
            'current_period_starts_at' => $periodStart,
            'current_period_ends_at' => $licence->current_period_ends_at,
            'ends_at' => $licence->current_period_ends_at,
            'auto_renew' => false,
        ])->save();

        return $mirror;
    }

    private function mirrorFor(OrganizationMember $member, OrganizationSubscription $licence): Subscription
    {
        $now = now();

        return Subscription::query()->create([
            'user_id' => $member->user_id,
            'plan_id' => $licence->plan_id,
            'organization_subscription_id' => $licence->getKey(),
            'status' => SubscriptionStatus::Active->value,
            'source' => self::SOURCE,
            'current_period_starts_at' => $now,
            'current_period_ends_at' => $licence->current_period_ends_at,
            'starts_at' => $now,
            'ends_at' => $licence->current_period_ends_at,
            'auto_renew' => false,
        ]);
    }

    private function organizationIsSuspended(OrganizationMember $member): bool
    {
        return Organization::query()->whereKey($member->organization_id)->first()?->isSuspended() === true;
    }

    /**
     * A removal or a departure ends the person's authority over the school, not just
     * their seat: `OrganizationPolicy::manage()` and `managers()` both read `role`
     * alone, so leaving it at `admin` keeps invites, join-code rotation, seat
     * purchases, member removal and the invoice PDFs reachable. A licence expiry is
     * not a revocation, and the owner's role is only ever moved by a transfer.
     */
    private function revokeManagementRole(OrganizationMember $member, string $reason): void
    {
        $revokes = in_array($reason, [
            OrganizationMember::RELEASE_ADMIN_REMOVED,
            OrganizationMember::RELEASE_MEMBER_LEFT,
        ], true);

        if (! $revokes) {
            return;
        }

        $role = OrganizationRole::normalize($member->role);

        if ($role === OrganizationRole::Owner || $role === OrganizationRole::Teacher) {
            return;
        }

        $member->forceFill(['role' => OrganizationRole::Teacher->value])->save();
        $this->invites->revokeOutrankedBy($member, auth()->user());

        $this->audit->record($member->organization_id, 'member.role_revoked', null, (int) $member->user_id, [
            'member_id' => (int) $member->getKey(),
            'from' => $role->value,
            'reason' => $reason,
        ]);
    }

    private function lockLicence(OrganizationMember $member, bool $required = true): ?OrganizationSubscription
    {
        $licence = OrganizationSubscription::query()
            ->where('organization_id', $member->organization_id)
            ->orderByRaw('CASE WHEN active_organization_id IS NULL THEN 1 ELSE 0 END')
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        if (! $licence instanceof OrganizationSubscription && $required) {
            throw SeatConflictException::of(SeatConflictException::LICENCE_INACTIVE);
        }

        return $licence;
    }

    private function isPaidSubscription(Subscription $subscription): bool
    {
        return (int) ($subscription->plan->price_minor ?? 0) > 0;
    }
}
