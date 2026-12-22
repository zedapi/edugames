<?php

namespace App\Services\Billing;

use App\Enums\SubscriptionStatus;
use App\Models\OrganizationMember;
use App\Models\Plan;
use App\Models\Subscription;
use App\Models\User;
use App\Services\Materials\MaterialUsageService;
use App\Services\Organizations\SeatService;
use App\Support\AccountDeletionWindow;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class FreeSubscriptionService
{
    public const PLAN_CODE = 'free';

    public const SOURCE = 'free';

    /**
     * Written when a paid activation opens its own row beside the grant. The grant is
     * a lifetime record rather than a period to absorb, so a purchase steps it aside
     * and this reason is what tells that stand-down apart from a grant a refund or an
     * administrator ended on purpose.
     */
    public const PURCHASE_PAUSED_REASON = 'superseded_by_purchase';

    /**
     * Put a user who holds no entitlement back on the free plan.
     *
     * The grant is one per account and it does not expire. An account that already
     * spent its grant is handed the same row back — its window is re-opened, while
     * the anchors the usage buckets are keyed on stay where the grant put them — so
     * a dormant account, an expired window, a period stood down by an organization
     * seat and a period stood down by a purchase all lead to the one grant rather
     * than to a fresh allowance. A grant that was ended on purpose (a refund
     * returning the plan to free, an administrator cancelling it) is never re-opened.
     * Organization seat rows are ignored: the seat lifecycle restores the teacher's
     * own paused plan.
     *
     * Idempotent and safe to call on every login and material access. Returns the
     * subscription the user now holds, or null when no grant may be made.
     */
    public function ensure(User $user): ?Subscription
    {
        return $this->provision($user, mayGrant: true);
    }

    /**
     * Re-open a grant this account already holds, and never mint one it does not.
     *
     * The callers are the paths that end a paid period without a person present — the
     * provider event that crosses a subscription out of an access-granting status, and a
     * settled refund. Restoring what the account had is O-77's fallback; minting a first
     * grant there would hand entitlement to an account that never received one, on an
     * anchor the ending of someone else's paid period chose. That first grant stays with
     * registration and login, where `ensure()` runs.
     */
    public function restore(User $user): ?Subscription
    {
        return $this->provision($user, mayGrant: false);
    }

    /**
     * Whether an erased account on this address already took its one-time allowances. Every key
     * version is checked, because a rotated secret un-matches every fingerprint written under
     * the old one — which would be a second gift for every address already erased.
     */
    private function giftAlreadySpent(User $user): bool
    {
        // SEC-01: the read is never gated on the flag. Turning the window off is the documented
        // rollback, and a rollback that re-opens the one-time gift for every erased address is
        // worse than the window itself; only the write belongs behind the flag.
        if (! Schema::hasTable('gift_address_fingerprints')) {
            return false;
        }

        $fingerprints = AccountDeletionWindow::fingerprints((string) $user->getAttribute('email'));

        if ($fingerprints === []) {
            return false;
        }

        return DB::table('gift_address_fingerprints')
            ->where('gift_spent', true)
            ->where(function ($match) use ($fingerprints): void {
                foreach ($fingerprints as $version => $fingerprint) {
                    $match->orWhere(fn ($pair) => $pair
                        ->where('key_version', $version)
                        ->where('email_fingerprint', $fingerprint));
                }
            })
            ->exists();
    }

    private function provision(User $user, bool $mayGrant): ?Subscription
    {
        if ($this->hasActiveSubscription($user)) {
            return null;
        }

        $plan = Plan::query()->where('code', self::PLAN_CODE)->first();

        if (! $plan instanceof Plan || $this->holdsOrganizationSeat($user)) {
            return null;
        }

        return DB::transaction(function () use ($user, $plan, $mayGrant): ?Subscription {
            // Serialize concurrent provisioning (login + material access can
            // race) on the user row, then re-check under the lock so we never
            // create a second free subscription.
            $lockedUser = User::query()->whereKey($user->getKey())->lockForUpdate()->first();

            if (! $lockedUser instanceof User
                || $this->hasActiveSubscription($lockedUser)
                || $this->holdsOrganizationSeat($lockedUser)) {
                return null;
            }

            $subscription = $this->resumeGrant($lockedUser, $plan)
                ?? ($mayGrant ? $this->grant($lockedUser, $plan) : null);

            if ($subscription instanceof Subscription) {
                // Force the caller's relation to reload the freshly granted plan.
                $user->unsetRelation('activeSubscription');
            }

            return $subscription;
        });
    }

    /**
     * The one row carrying this account's lifetime grant, or null when it was never
     * made. `subscriptions.source` is the marker: a paid activation rewrites
     * `plan_id`, both period anchors and the status, but it is absent from that
     * attribute set, so the source survives every purchase and every refund.
     *
     * Public because the usage meter keys a lifetime allowance on this row rather
     * than on whichever subscription happens to be active.
     */
    public function grantSubscriptionFor(User $user): ?Subscription
    {
        return $this->grantQuery($user)->orderByDesc('id')->first();
    }

    /**
     * Step the lifetime grant aside for a paid period instead of consuming it.
     *
     * A paid activation used to re-plan this very row: its `feature_usages` rows were
     * deleted with the activation and `current_period_starts_at` moved to the purchase
     * date, so the account came back from a lapsed paid period with a fresh allowance
     * instead of the remainder O-77 promises it. Nothing here moves — not the plan,
     * not either anchor, not `starts_at` — only the status carries the stand-down,
     * which is what keeps the row out of every access-granting read while the paid
     * period runs and what lets `ensure()` find it again afterwards.
     *
     * Called from the paid activation, inside its transaction and under the lock it
     * already holds on the user row. A grant an older activation already re-planned
     * is left alone: that row *is* the paid subscription and must still be extended.
     * An absent free plan row leaves the activation exactly as it was.
     */
    public function standDownGrant(User $user): void
    {
        $freePlanId = Plan::query()->where('code', self::PLAN_CODE)->value('id');

        if ($freePlanId === null) {
            return;
        }

        $granted = $this->grantQuery($user)
            ->where('plan_id', $freePlanId)
            ->whereIn('status', SubscriptionStatus::accessGrantingValues())
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        if (! $granted instanceof Subscription) {
            return;
        }

        $granted->forceFill([
            'status' => SubscriptionStatus::Cancelled->value,
            'cancellation_reason' => self::PURCHASE_PAUSED_REASON,
            'cancelled_at' => now(),
            'auto_renew' => false,
            'payment_method_id' => null,
        ])->save();

        $user->unsetRelation('activeSubscription');
    }

    /**
     * Re-open the account's own free grant. The row is found by `subscriptions.source`
     * first, the marker no activation rewrites, and `plan_id` is put back to the free
     * plan with it — resuming by source alone would re-open a lapsed buyer on the plan
     * they stopped paying for. Neither anchor is moved forward, because
     * `feature_usages` is keyed on them and a forward move hands the account a second
     * allowance; `current_period_starts_at` is pulled back onto the grant date when an
     * older activation moved it, which is the only direction that can re-join a spent
     * bucket rather than open an empty one.
     */
    private function resumeGrant(User $user, Plan $plan): ?Subscription
    {
        $granted = $this->grantRecordQuery($user, $plan)
            // The marked row always wins: a free-plan row an administrator or the
            // legacy import wrote is a grant record only in the absence of one.
            ->orderByRaw('case when source = ? then 0 else 1 end', [self::SOURCE])
            ->orderByDesc('id')
            ->lockForUpdate()
            ->first();

        if (! $granted instanceof Subscription || ! $this->isResumable($granted)) {
            return null;
        }

        $periodEnds = now()->addMonthNoOverflow();

        $attributes = [
            'plan_id' => $plan->getKey(),
            'status' => SubscriptionStatus::Active->value,
            'cancelled_at' => null,
            'cancel_requested_at' => null,
            'cancellation_reason' => null,
            'cancel_at_period_end' => false,
            'current_period_ends_at' => $periodEnds,
            'ends_at' => $periodEnds,
            // A paid period may have left its renewal wiring on the row. The free
            // plan is never charged, so no card stays attached to it.
            'auto_renew' => false,
            'payment_method_id' => null,
            // A row the provider ended keeps no provider key: left in place, a later provider
            // event could end the grant again and a new checkout would be refused as a second
            // live provider subscription (O-111).
            'provider_subscription_id' => null,
            'renews_at' => null,
        ];

        $anchor = $granted->starts_at;

        if ($anchor !== null
            && ($granted->current_period_starts_at === null
                || $granted->current_period_starts_at->greaterThan($anchor))) {
            $attributes['current_period_starts_at'] = $anchor;
        }

        $granted->forceFill($attributes)->save();

        return $granted;
    }

    /**
     * Which ended free periods may come back. An elapsed window still carries an
     * access-granting status — nothing writes the row when it runs out — while a seat
     * stand-down and a purchase stand-down each carry their own reason, and an expiry or
     * cancellation on a provider-managed row is the provider ending the paid period an older
     * activation wrote onto the grant (O-111): the panel refuses to edit such a row, so no
     * local decision wrote it. A suspension the provider can still recover is not that end. Every other terminal state was written by a decision (a
     * refund, an administrator) and stays terminal.
     */
    private function isResumable(Subscription $granted): bool
    {
        if (in_array($granted->statusValue(), SubscriptionStatus::accessGrantingValues(), true)) {
            return true;
        }

        if ($granted->isProviderManaged()
            && $granted->cancellation_reason !== Subscription::PROVIDER_SUSPENDED_REASON
            && in_array($granted->statusValue(), [SubscriptionStatus::Expired->value, SubscriptionStatus::Cancelled->value], true)) {
            return true;
        }

        return $granted->hasStatus(SubscriptionStatus::Cancelled)
            && in_array(
                (string) $granted->cancellation_reason,
                [SeatService::PERSONAL_PAUSED_REASON, self::PURCHASE_PAUSED_REASON],
                true,
            );
    }

    private function grant(User $user, Plan $plan): ?Subscription
    {
        if (! $this->isEligibleForGrant($user, $plan)) {
            return null;
        }

        $now = now();
        $periodEnds = $now->copy()->addMonthNoOverflow();

        $subscription = $user->subscriptions()->create([
            'plan_id' => $plan->getKey(),
            'status' => SubscriptionStatus::Active,
            'source' => self::SOURCE,
            'current_period_starts_at' => $now,
            'current_period_ends_at' => $periodEnds,
            'starts_at' => $now,
            'ends_at' => $periodEnds,
            'auto_renew' => false,
        ]);

        if (! $subscription instanceof Subscription) {
            return null;
        }

        // O-134: the free plan is plain access and is never refused, but its one-time
        // allowances are the gift, and the gift is once per address. This is the only read of
        // the fingerprints, and only a first grant reaches it: `restore()` mints nothing.
        if ($this->giftAlreadySpent($user)) {
            $subscription->setRelation('plan', $plan);
            // Resolved here, not injected: the meter is built on this service.
            app(MaterialUsageService::class)->markLifetimeAllowancesSpent($user, $subscription);
        }

        return $subscription;
    }

    private function hasActiveSubscription(User $user): bool
    {
        return Subscription::query()->where('user_id', $user->getKey())->grantingAt(now())->exists();
    }

    /**
     * A teacher still holding an organization seat is managed by the seat
     * lifecycle, not here. Without this, a suspended seat would spend the free
     * period on a pause the teacher did not choose, and `SeatService` would have
     * nothing left to hand back when the seat is finally released.
     */
    private function holdsOrganizationSeat(User $user): bool
    {
        return OrganizationMember::query()
            ->where('held_seat_user_id', $user->getKey())
            ->exists();
    }

    /**
     * Eligible for a first grant only when the account has never held one. Two facts
     * refuse it: a personal row carrying the free source, which is the grant itself
     * however many times a purchase re-planned it, and a personal row sitting on the
     * free plan, which is what a refund writes when it closes a paid period. Keying
     * on the plan alone was what let an activation rewrite the grant row and a later
     * lapse mint a second lifetime allowance on a fresh anchor.
     *
     * A user still holding an organization seat is never eligible: a suspension would
     * otherwise start their free window during a pause they did not choose, and it
     * would be spent by the time the seat is actually released.
     */
    private function isEligibleForGrant(User $user, Plan $plan): bool
    {
        if ($this->holdsOrganizationSeat($user)) {
            return false;
        }

        return ! $this->grantRecordQuery($user, $plan)->exists();
    }

    /**
     * Every personal row that counts as this account's grant record: the marked one,
     * and a row sitting on the free plan, which is what a refund writes when it closes
     * a paid period and what an administrator writes by hand. It is deliberately the
     * same set on both sides — `resumeGrant()` searches it and `isEligibleForGrant()`
     * refuses on it — so no row can be invisible to one and decisive for the other.
     *
     * @return HasMany<Subscription, User>
     */
    private function grantRecordQuery(User $user, Plan $plan): HasMany
    {
        return $user->subscriptions()
            ->whereNull('organization_subscription_id')
            ->where(function ($query) use ($plan): void {
                $query->where('source', self::SOURCE)
                    ->orWhere('plan_id', $plan->getKey());
            });
    }

    /**
     * Personal rows carrying the grant marker. An organization seat mirror is owned
     * by its licence and is never the account's own grant.
     *
     * @return HasMany<Subscription, User>
     */
    private function grantQuery(User $user): HasMany
    {
        return $user->subscriptions()
            ->whereNull('organization_subscription_id')
            ->where('source', self::SOURCE);
    }
}
