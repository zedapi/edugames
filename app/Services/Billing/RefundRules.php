<?php

namespace App\Services\Billing;

use App\Enums\PaymentStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Payment;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\RefundRequest;
use App\Models\Subscription;
use App\Services\Billing\Refunds\RefundGatewayResult;
use Illuminate\Database\Eloquent\Builder;

/**
 * The two refund entry paths — the provider webhook and the admin panel — decide
 * the same two facts. They are written here once so a refusal or a downgrade
 * cannot hold on one path and not the other.
 */
class RefundRules
{
    /**
     * Automatic renewals the owner allows an account to have returned inside one
     * rolling year (O-41). Counted apart from the lifetime allowance below.
     */
    public const RENEWAL_REFUNDS_PER_YEAR = 2;

    private const OPEN_REFUND_STATUSES = [
        RefundGatewayResult::PROCESSING,
        RefundGatewayResult::PENDING_MANUAL_REVIEW,
    ];

    /**
     * One refund per user for life, across every channel, for a payment the buyer
     * initiated. Every completed refund leaves the payment `Refunded`, so that status
     * is the durable marker; the payment being refunded is excluded, so a retry or a
     * second partial refund of that same payment is not read as a second allowance.
     * A payment still `Paid` spends it too while it carries an open claim: a refund row
     * in flight or held, or an approved support request. With `$claim`, only payments whose
     * claim opened before this payment's own count (`claimPosition()`), so exactly one of
     * two held claims, of either kind, can still settle.
     * A row that moved no money (synthetic, zero-amount, or an admin grant) spends nothing.
     *
     * A payment for a licence is counted by its school over all its licences, whoever paid,
     * and never beside the personal payments of that person. One that gave the school nothing
     * is always returned and spends nothing.
     *
     * An automatic renewal is a charge the buyer did not initiate, so it neither spends
     * that lifetime allowance nor is refused by one already spent: it carries its own
     * window, capped per rolling year. The branch is on payment type and never on
     * provider code, so it covers the local card-token rail the day it is enabled
     * (ARCH-39, ARCH-41).
     */
    public static function allowanceIsSpent(Payment $payment, PaymentTransaction|RefundRequest|null $claim = null): bool
    {
        $position = $claim !== null && (int) $claim->payment_id === (int) $payment->getKey()
            ? self::claimPosition((int) $payment->getKey())
            : null;

        $forSchool = $payment->organization_subscription_id !== null;
        $schoolId = $forSchool ? $payment->organizationSubscription()->value('organization_id') : null;

        if ($forSchool && ! self::gaveLicence(Payment::query()->whereKey($payment->getKey()))->exists()) {
            return false;
        }

        if ($forSchool && $schoolId === null) {
            return true;
        }

        $refunded = Payment::query()
            ->when(
                $forSchool,
                fn (Builder $ofSchool): Builder => self::gaveLicence($ofSchool)
                    ->whereHas('organizationSubscription', fn (Builder $licence): Builder => $licence->where('organization_id', $schoolId)),
                fn (Builder $personal): Builder => $personal
                    ->where('user_id', $payment->user_id)
                    ->whereNull('organization_subscription_id'),
            )
            ->whereKeyNot($payment->getKey())
            ->where(fn (Builder $spent): Builder => $spent
                ->where('status', PaymentStatus::Refunded)
                ->orWhereHas('transactions', fn (Builder $refund): Builder => $refund
                    ->where('type', 'refund')
                    ->whereIn('status', self::OPEN_REFUND_STATUSES))
                ->orWhereHas('refundRequest', fn (Builder $request): Builder => $request
                    ->where('status', RefundRequest::STATUS_APPROVED)))
            ->withdrawalBalanceEligible()
            ->where('amount_minor', '>', 0)
            ->whereDoesntHave('provider', fn (Builder $provider): Builder => $provider->where('code', 'admin_grant'))
            ->with('intent:id,metadata')
            ->get()
            ->filter(fn (Payment $row): bool => $position === null
                || $row->status === PaymentStatus::Refunded
                || self::precedes(self::claimPosition((int) $row->getKey()), $position));

        if ($forSchool) {
            return $refunded->isNotEmpty();
        }

        if (! self::isAutomaticRenewal($payment)) {
            return $refunded->contains(fn (Payment $row): bool => ! self::isAutomaticRenewal($row));
        }

        $windowStart = now()->subYear();

        return $refunded
            ->filter(fn (Payment $row): bool => self::isAutomaticRenewal($row))
            // A refunded row with no `refunded_at` cannot be placed outside the window,
            // so it is counted inside it: the permissive reading hands out an extra refund.
            ->filter(fn (Payment $row): bool => $row->refunded_at === null
                || $row->refunded_at->greaterThanOrEqualTo($windowStart))
            ->count() >= self::RENEWAL_REFUNDS_PER_YEAR;
    }

    /**
     * Leaves out money that is or was only held: no row of it was ever applied, or none could
     * be written because the settlement failed.
     *
     * @param  Builder<Payment>  $payments
     * @return Builder<Payment>
     */
    private static function gaveLicence(Builder $payments): Builder
    {
        return $payments->where(fn (Builder $gave): Builder => $gave
            ->whereHas('licenceEntries', fn (Builder $entry): Builder => $entry->whereNotNull('applied_at'))
            ->orWhere(fn (Builder $unwritten): Builder => $unwritten
                ->whereDoesntHave('licenceEntries')
                ->whereDoesntHave('intent', fn (Builder $order): Builder => $order->whereNotNull('metadata->licence_activation_error'))));
    }

    public static function allowanceRefusalKey(Payment $payment): string
    {
        return $payment->organization_subscription_id === null
            ? 'admin.payments.errors.refund_allowance_spent'
            : 'admin.payments.errors.refund_allowance_spent_school';
    }

    public static function hasOpenClaim(int $paymentId, bool $locked = false): bool
    {
        $refunds = PaymentTransaction::query()
            ->where('payment_id', $paymentId)
            ->where('type', 'refund')
            ->whereIn('status', self::OPEN_REFUND_STATUSES);
        $requests = RefundRequest::query()
            ->where('payment_id', $paymentId)
            ->whereIn('status', [RefundRequest::STATUS_PENDING, RefundRequest::STATUS_APPROVED]);

        if ($locked) {
            $refunds->getQuery()->lockForUpdate();
            $requests->getQuery()->lockForUpdate();
        }

        return $refunds->exists() || $requests->exists();
    }

    public static function carriedIntoUpgrade(Payment $payment, bool $locked = false): bool
    {
        if ($payment->subscription_id === null) {
            return false;
        }

        $query = Payment::query()
            ->with('intent:id,metadata')
            ->where('subscription_id', $payment->subscription_id)
            ->whereKeyNot($payment->getKey())
            ->where('status', PaymentStatus::Paid);

        if ($locked) {
            $query->getQuery()->lockForUpdate();
        }

        return $query->get()->contains(function (Payment $upgrade) use ($payment, $locked): bool {
            if ((int) data_get($upgrade->intent?->metadata, 'proration_credit_minor', 0) <= 0) {
                return false;
            }

            $basisId = (int) data_get($upgrade->intent?->metadata, 'proration_basis_payment_id')
                ?: (int) self::settledBefore($upgrade, $locked)?->getKey();

            return $basisId === (int) $payment->getKey();
        });
    }

    private static function settledBefore(Payment $upgrade, bool $locked = false): ?Payment
    {
        $query = Payment::query()
            ->where('subscription_id', $upgrade->subscription_id)
            ->whereKeyNot($upgrade->getKey())
            ->whereIn('status', [PaymentStatus::Paid, PaymentStatus::Refunded])
            ->withdrawalBalanceEligible()
            ->where(fn (Builder $earlier): Builder => $earlier
                ->where('paid_at', '<', $upgrade->paid_at)
                ->orWhere(fn (Builder $tied): Builder => $tied
                    ->where('paid_at', $upgrade->paid_at)
                    ->where('id', '<', $upgrade->getKey())))
            ->orderByDesc('paid_at')
            ->orderByDesc('id');

        if ($locked) {
            $query->getQuery()->lockForUpdate();
        }

        return $query->first();
    }

    public static function hasEarlierOpenRequest(Payment $payment, ?int $exceptRequestId): bool
    {
        $query = RefundRequest::query()->where('open_user_id', $payment->user_id);

        if ($exceptRequestId !== null) {
            $query->whereKeyNot($exceptRequestId);
        }

        $query->getQuery()->lockForUpdate();
        $open = $query->first();

        if (! $open instanceof RefundRequest) {
            return false;
        }

        if ($open->status !== RefundRequest::STATUS_APPROVED) {
            return true;
        }

        if (self::requestIsSettled($open)) {
            return false;
        }

        $own = self::claimPosition((int) $payment->getKey());

        return $own === null || self::precedes(self::claimPosition((int) $open->payment_id), $own);
    }

    private static function requestIsSettled(RefundRequest $request): bool
    {
        return Payment::query()
            ->whereKey($request->payment_id)
            ->where('status', PaymentStatus::Refunded)
            ->exists()
            || ($request->refund_transaction_id !== null && PaymentTransaction::query()
                ->whereKey($request->refund_transaction_id)
                ->where('status', RefundGatewayResult::REFUNDED)
                ->exists());
    }

    /**
     * Opening second, then refund row before request, then id: two claims never tie.
     *
     * @return array{int, int, int}|null
     */
    private static function claimPosition(int $paymentId): ?array
    {
        return self::positionOf(
            PaymentTransaction::query()
                ->where('payment_id', $paymentId)
                ->where('type', 'refund')
                ->whereIn('status', self::OPEN_REFUND_STATUSES)
                ->get(['id', 'created_at']),
            RefundRequest::query()
                ->where('payment_id', $paymentId)
                ->where('status', RefundRequest::STATUS_APPROVED)
                ->first(['id', 'approved_at', 'reviewed_at', 'created_at']),
        );
    }

    /**
     * @param  iterable<PaymentTransaction>  $openRefunds
     * @return array{int, int, int}|null
     */
    private static function positionOf(iterable $openRefunds, ?RefundRequest $approvedRequest): ?array
    {
        $positions = [];

        foreach ($openRefunds as $refund) {
            $positions[] = [(int) $refund->created_at?->getTimestamp(), 0, (int) $refund->getKey()];
        }

        if ($approvedRequest instanceof RefundRequest) {
            $approvedAt = $approvedRequest->approved_at ?? $approvedRequest->reviewed_at ?? $approvedRequest->created_at;
            $positions[] = [(int) $approvedAt?->getTimestamp(), 1, (int) $approvedRequest->getKey()];
        }

        if ($positions === []) {
            return null;
        }

        usort($positions, fn (array $left, array $right): int => $left <=> $right);

        return $positions[0];
    }

    /**
     * @param  array{int, int, int}|null  $candidate
     * @param  array{int, int, int}  $position
     */
    private static function precedes(?array $candidate, array $position): bool
    {
        return $candidate !== null && ($candidate <=> $position) < 0;
    }

    /**
     * The renewal marker `createProviderOriginIntent()` writes. Absence is never a
     * renewal: a payment with no intent, or an intent with no marker, is treated as
     * buyer-initiated and keeps the stricter lifetime rule.
     */
    public static function isAutomaticRenewal(Payment $payment): bool
    {
        return ($payment->intent?->metadata['renewal_origin'] ?? null) === true;
    }

    /**
     * Refunding one automatic renewal returns that cycle's money and nothing else: the
     * published refund policy says the subscription continues and the next renewal charge
     * is made as scheduled, so the plan, status, period and provider linkage are left
     * untouched. A payment the buyer initiated — the first charge or a one-off — still
     * forfeits the access it bought. Absence of the renewal marker is read as
     * buyer-initiated, which is the stricter branch.
     */
    public static function refundEndsSubscription(Payment $payment): bool
    {
        return ! self::isAutomaticRenewal($payment);
    }

    /**
     * Rails whose provider is the merchant of record and returns the money to the card
     * itself. `click`/`click_card` are absent while their reversal contract is uncertified:
     * a local refund is still a transfer made by hand, and certifying that contract moves
     * this list and the published refund clause together.
     */
    private const CARD_REVERSAL_PROVIDERS = ['lemon_squeezy'];

    /**
     * Where an approved refund's money goes, stated per rail by the published refund
     * policy: the international card payment is returned to the card it was made with and
     * no bank details are asked for, while the local rails are paid back against details
     * collected in the support ticket. An absent or unknown provider takes the local
     * branch — promising a card reversal that never arrives is the worse half of the pair.
     */
    public static function returnsToOriginalCard(Payment $payment): bool
    {
        return in_array(
            strtolower(trim((string) $payment->provider?->code)),
            self::CARD_REVERSAL_PROVIDERS,
            true,
        );
    }

    /**
     * One open request per account, probed on the `refund_requests.open_user_id` unique
     * index so which statuses count as open is defined once, in the stored expression.
     * Read at intake, re-read under the lock at approval and at manual settlement, so a
     * request opened between the two cannot be approved twice.
     */
    public static function hasOpenRequest(int $userId, ?int $exceptRequestId = null, bool $locked = false): bool
    {
        $query = RefundRequest::query()->where('open_user_id', $userId);

        if ($exceptRequestId !== null) {
            $query->whereKeyNot($exceptRequestId);
        }

        if ($locked) {
            $query->getQuery()->lockForUpdate();
        }

        return $query->exists();
    }

    public static function freePlan(): ?Plan
    {
        return Plan::query()->where('code', FreeSubscriptionService::PLAN_CODE)->first();
    }

    /**
     * Keeping the paid plan with a future period end leaves a live-looking tariff in
     * the sidebar and lets FreeSubscriptionService elect this row as the latest
     * non-free subscription, minting a fresh free month every time the previous one
     * lapses. A purchase stands the account's own grant aside rather than consuming it,
     * so that grant is what comes back; the plan written here only stops this row from
     * reading as a live paid tariff.
     *
     * `$freePlan` is nullable because `RefundService::finalize()`, the sole caller,
     * runs after the gateway has already returned the money and cannot refuse, so it
     * closes the period whatever the plan table holds. `plan_id` is the one field that
     * needs the row; every other field here is what makes the subscription inert, and
     * a subscription left open is the defect, not a stale `plan_id`.
     */
    public static function returnSubscriptionToFree(Subscription $subscription, ?Plan $freePlan, string $reason): void
    {
        $now = now();

        $attributes = [
            'status' => SubscriptionStatus::Refunded->value,
            'cancelled_at' => $now,
            'cancel_at_period_end' => false,
            'cancel_requested_at' => $now,
            'cancellation_reason' => $reason,
            'auto_renew' => false,
            // The three travel together: a frozen amount left behind still names the refunded
            // plan's price, and a card left linked would re-enter the due set the moment any
            // path set `auto_renew` again.
            'renewal_amount_minor' => null,
            'payment_method_id' => null,
            'current_period_ends_at' => $now,
            'ends_at' => $now,
        ];

        if ($freePlan instanceof Plan) {
            $attributes['plan_id'] = $freePlan->getKey();
        }

        $previousEndsAt = $subscription->effectivePeriodEndsAt();
        $subscription->forceFill($attributes)->save();
        SubscriptionQueue::rowEnded($subscription, $subscription->current_period_starts_at, $previousEndsAt);
    }
}
