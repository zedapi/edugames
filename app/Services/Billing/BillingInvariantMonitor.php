<?php

namespace App\Services\Billing;

use App\Enums\PaymentStatus;
use App\Enums\SeatStatus;
use App\Enums\SubscriptionStatus;
use App\Models\Organization;
use App\Models\OrganizationLicenceEntry;
use App\Models\OrganizationMember;
use App\Models\OrganizationSubscription;
use App\Models\Payment;
use App\Models\PaymentIntent;
use App\Models\PaymentTransaction;
use App\Models\Plan;
use App\Models\PlanPriceCampaign;
use App\Models\PlanProviderPrice;
use App\Models\Subscription;
use App\Services\Organizations\OrganizationInvoiceService;
use App\Services\Billing\Refunds\RefundGatewayResult;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;

class BillingInvariantMonitor
{
    public function snapshot(int $staleMinutes = 30): array
    {
        $threshold = now()->subMinutes(max(1, $staleMinutes));
        $manualReview = PaymentTransaction::query()
            ->where('type', 'refund')
            ->where('status', RefundGatewayResult::PENDING_MANUAL_REVIEW);
        $oldestManualReview = (clone $manualReview)->min('updated_at');

        // Count duplicate (subscription, period) renewal groups in SQL instead of
        // materialising every paid renewal intent into memory. json_extract is
        // portable across sqlite and MySQL (only json_unquote is MySQL-only), and
        // the query returns one row per duplicate group, not per intent.
        $subIdExpr = "json_extract(metadata, '$.renewal_subscription_id')";
        $periodExpr = "json_extract(metadata, '$.renewal_period')";

        $duplicatePaidRenewalPeriods = PaymentIntent::query()
            ->where('status', 'paid')
            ->whereNotNull('metadata->renewal_subscription_id')
            ->selectRaw("{$subIdExpr} as renewal_subscription_id, {$periodExpr} as renewal_period")
            ->groupByRaw("{$subIdExpr}, {$periodExpr}")
            ->havingRaw('COUNT(*) > 1')
            ->get()
            ->count();

        return [
            'stale_processing_refunds' => PaymentTransaction::query()
                ->where('type', 'refund')
                ->where('status', RefundGatewayResult::PROCESSING)
                ->where('updated_at', '<', $threshold)
                ->count(),
            'manual_review_refunds' => (clone $manualReview)->count(),
            'manual_review_oldest_age_seconds' => $oldestManualReview
                ? max(0, now()->diffInSeconds($oldestManualReview, absolute: true))
                : 0,
            'over_refunded_payments' => Payment::query()
                ->whereRaw("(SELECT COALESCE(SUM(pt.amount_minor), 0) FROM payment_transactions pt WHERE pt.payment_id = payments.id AND pt.type = 'refund' AND pt.status = 'refunded') > payments.amount_minor")
                ->count(),
            // A partial provider refund deliberately leaves the payment `Paid`, so only a
            // charge whose settled refunds already cover it diverges from `refunded`.
            // Counting every partial instead makes the invariant page on healthy data
            // from the first one and never clear.
            'refund_payment_status_divergence' => PaymentTransaction::query()
                ->where('type', 'refund')
                ->where('status', 'refunded')
                ->whereHas('payment', fn ($query) => $query
                    ->where('status', '!=', 'refunded')
                    ->whereRaw("(SELECT COALESCE(SUM(pt.amount_minor), 0) FROM payment_transactions pt WHERE pt.payment_id = payments.id AND pt.type = 'refund' AND pt.status = 'refunded') >= payments.amount_minor"))
                ->count(),
            'charge_payment_status_divergence' => PaymentTransaction::query()
                ->where('type', 'charge')
                ->where('status', 'paid')
                ->whereHas('payment', fn ($query) => $query->whereNotIn('status', ['paid', 'refunded']))
                ->count(),
            // A refunded automatic renewal is supposed to leave the subscription
            // running (`RefundRules::refundEndsSubscription()`), so counting it here
            // makes the invariant alarm on healthy data and stay alarmed. A payment
            // carrying no intent at all is still counted: absence is not proof of a
            // renewal.
            'refunded_subscription_still_active' => Payment::query()
                ->where('status', 'refunded')
                ->whereHas('subscription', fn ($query) => $query->whereIn('status', SubscriptionStatus::accessGrantingValues()))
                ->whereDoesntHave('intent', fn ($query) => $query->where('metadata->renewal_origin', true))
                ->whereNotIn('subscription_id', Payment::query()
                    ->select('subscription_id')
                    ->whereNotNull('subscription_id')
                    ->where('status', PaymentStatus::Paid->value)
                    ->withdrawalBalanceEligible())
                ->count(),
            'duplicate_paid_renewal_periods' => $duplicatePaidRenewalPeriods,
            // A renewal charge whose named subscription could not be renewed fails
            // closed (activateSubscription returns null): money captured, nothing
            // granted, and only this counter and the error log make it visible. A
            // payment that left `paid` (refunded reconciliation) clears its row here.
            'renewal_paid_without_subscription' => PaymentIntent::query()
                ->where('status', 'paid')
                ->whereNotNull('metadata->renewal_subscription_id')
                ->whereNull('subscription_id')
                ->whereHas('payment', fn ($query) => $query->where('status', 'paid'))
                ->count(),
            'renewal_intents_unsent_unresolved' => PaymentIntent::query()->unsentCardRenewal(now())->count(),
            'card_purchases_unanswered' => PaymentIntent::query()->overdueCardPurchase(now())->count(),
            'paid_payments_outside_published_prices' => $this->paidPaymentsOutsidePublishedPrices(),
            'campaign_renewals_below_their_opening_amount' => $this->campaignRenewalsBelowOpeningAmount(),
            ...$this->organizationSnapshot(),
        ];
    }

    /**
     * A first purchase that landed at an amount this platform does not publish: neither an
     * active plan price on any rail, nor a live campaign amount. A stale catalog cache after a
     * price change, or a rail left quoting a withdrawn figure, is invisible anywhere else.
     *
     * The window is what keeps it zero on healthy data. Every published amount stops matching
     * the day it is withdrawn, so the comparison starts at the last catalog change — the
     * newest plan edit or the newest campaign that has already ended — and never reaches the
     * history priced before it. It is also capped at a week, so the set stays small. Renewals
     * are excluded outright: `subscriptions.renewal_amount_minor` is frozen per subscription,
     * so a grandfathered renewal charges a withdrawn amount by design (R-A.3, O-10).
     */
    private function paidPaymentsOutsidePublishedPrices(): int
    {
        $published = $this->publishedPersonalAmountsMinor();

        if ($published === []) {
            return 0;
        }

        return Payment::query()
            ->with('intent:id,metadata')
            ->where('status', PaymentStatus::Paid->value)
            ->whereNull('organization_subscription_id')
            ->where('currency', 'UZS')
            ->where('created_at', '>=', $this->publishedPricesComparableSince())
            ->whereNotIn('amount_minor', $published)
            ->get(['id', 'amount_minor', 'payment_intent_id', 'is_synthetic'])
            // A promo, an upgrade credit, a renewal at a frozen amount and an administrative
            // grant each produce an amount on purpose, so only a charge that claims to be the
            // plain published price is compared.
            ->reject(function (Payment $payment): bool {
                $metadata = $payment->intent?->metadata;

                return (bool) $payment->is_synthetic
                    || $metadata === null
                    || data_get($metadata, 'renewal_subscription_id') !== null
                    || data_get($metadata, 'renewal_origin') === true
                    || (int) data_get($metadata, 'discount_amount_minor', 0) !== 0
                    || (int) data_get($metadata, 'proration_credit_minor', 0) !== 0;
            })
            ->count();
    }

    /**
     * The moment the currently published prices became the whole truth: the newest plan edit,
     * or the end of the newest campaign that has already closed, whichever is later. Capped at
     * a week so the compared set stays small on a catalog that has not moved in months.
     */
    private function publishedPricesComparableSince(): \Illuminate\Support\Carbon
    {
        $planChangedAt = Plan::query()
            ->where('is_active', true)
            ->where('is_public', true)
            ->where('is_team', false)
            ->max('updated_at');
        $campaignEndedAt = PlanPriceCampaign::query()
            ->whereNotNull('ends_at')
            ->where('ends_at', '<=', now())
            ->max('ends_at');

        $candidates = collect([$planChangedAt, $campaignEndedAt, now()->subDays(7)])
            ->filter()
            ->map(fn (mixed $moment): \Illuminate\Support\Carbon => \Illuminate\Support\Carbon::parse($moment));

        return $candidates->sortDesc()->first() ?? now()->subDays(7);
    }

    /**
     * The campaign's own freeze invariant: a saved-card subscription opened at a campaign
     * price renews at the amount it opened at (O-10). A row frozen below the amount its own
     * opening intent recorded is charging less than the buyer ever agreed to, and nothing
     * else compares the two.
     *
     * Only the newest paid intent of each subscription is read. A plan change re-freezes the
     * row against the new plan, so an older campaign intent still pointing at it would make
     * this non-zero with nothing wrong.
     */
    private function campaignRenewalsBelowOpeningAmount(): int
    {
        return PaymentIntent::query()
            ->where('status', 'paid')
            ->whereNotNull('subscription_id')
            ->where('metadata->campaign_discount_minor', '>', 0)
            ->whereRaw('payment_intents.id = (select max(latest.id) from payment_intents as latest'
                .' where latest.subscription_id = payment_intents.subscription_id and latest.status = ?)', ['paid'])
            ->whereHas('subscription', fn (Builder $renewing) => $renewing
                ->where('auto_renew', true)
                ->whereNull('organization_subscription_id')
                ->whereNotNull('renewal_amount_minor'))
            ->with('subscription:id,renewal_amount_minor')
            ->get(['id', 'metadata', 'subscription_id'])
            ->filter(fn (PaymentIntent $intent): bool => $intent->subscription instanceof Subscription
                && (int) $intent->subscription->renewal_amount_minor < (int) data_get($intent->metadata, 'amount_after_minor', 0))
            ->count();
    }

    /**
     * Every amount a personal rail may charge for a plan right now: its list price, that price
     * plus each configured rail markup, and the same pair less each live campaign amount.
     *
     * @return array<int, int>
     */
    private function publishedPersonalAmountsMinor(): array
    {
        $plans = Plan::query()
            ->where('is_active', true)
            ->where('is_public', true)
            ->where('is_team', false)
            ->where('price_minor', '>', 0)
            ->where(fn (Builder $soum) => $soum->whereNull('currency')->orWhere('currency', 'UZS'))
            ->get(['id', 'price_minor']);

        if ($plans->isEmpty()) {
            return [];
        }

        $planIds = $plans->pluck('id')->all();
        $markupsByPlan = PlanProviderPrice::query()
            ->whereIn('plan_id', $planIds)
            ->get(['plan_id', 'markup_minor'])
            ->groupBy('plan_id');
        $campaignsByPlan = app(PlanPriceCampaignService::class)
            ->resolvableCampaigns()
            ->whereIn('plan_id', $planIds)
            ->groupBy('plan_id');

        $amounts = [];

        foreach ($plans as $plan) {
            $markups = $markupsByPlan
                ->get($plan->getKey(), collect())
                ->map(fn (PlanProviderPrice $price): int => max(0, (int) $price->markup_minor))
                ->push(0)
                ->unique();
            $bases = $campaignsByPlan
                ->get($plan->getKey(), collect())
                ->map(fn (PlanPriceCampaign $campaign): int => (int) $plan->price_minor - (int) $campaign->amount_minor)
                ->push((int) $plan->price_minor)
                ->filter(fn (int $base): bool => $base > 0);

            foreach ($bases as $base) {
                foreach ($markups as $markup) {
                    $amounts[] = $base + $markup;
                }
            }
        }

        return array_values(array_unique($amounts));
    }

    /**
     * Seat drift is invisible without these: an oversold licence, a seat with no
     * mirror, or a user holding two access-granting subscriptions all look normal
     * on any single screen.
     *
     * @return array<string, int>
     */
    private function organizationSnapshot(): array
    {
        $seatConsuming = SeatStatus::seatConsumingValues();

        $licences = OrganizationSubscription::query()
            ->whereNotNull('active_organization_id')
            ->get(['id', 'organization_id', 'seats_used']);

        // One grouped count for every licence rather than one COUNT per licence in a
        // PHP loop: this runs on a ten-minute schedule and the loop's cost grew with
        // every school. An organization with no seated member is absent from the
        // result and reads as zero, which is what the drift comparison needs.
        $seatedPerOrganization = $licences->isEmpty()
            ? collect()
            : OrganizationMember::query()
                ->whereIn('organization_id', $licences->pluck('organization_id')->unique()->all())
                ->whereIn('seat_status', $seatConsuming)
                ->groupBy('organization_id')
                ->pluck(DB::raw('COUNT(*)'), 'organization_id');

        $seatsUsedDrift = $licences
            ->filter(fn (OrganizationSubscription $licence): bool => (int) ($seatedPerOrganization[$licence->organization_id] ?? 0) !== (int) $licence->seats_used)
            ->count();

        // Scoped to seated users on purpose: an admin grant legitimately stacks a
        // second future-dated row for an ordinary customer, so a global "two
        // access-granting rows" count would alert on healthy data. What must never
        // happen is a seat mirror coexisting with a personal subscription.
        $seatedUsersWithPersonalSubscription = Subscription::query()
            ->whereNotNull('organization_subscription_id')
            ->whereIn('status', SubscriptionStatus::accessGrantingValues())
            ->whereExists(function ($query): void {
                $query->select(DB::raw(1))
                    ->from('subscriptions as personal')
                    ->whereColumn('personal.user_id', 'subscriptions.user_id')
                    ->whereColumn('personal.id', '!=', 'subscriptions.id')
                    ->whereNull('personal.organization_subscription_id')
                    ->whereIn('personal.status', SubscriptionStatus::accessGrantingValues())
                    ->where(function ($inner): void {
                        $inner->whereNull('personal.current_period_ends_at')
                            ->orWhere('personal.current_period_ends_at', '>=', now());
                    });
            })
            ->count();

        return [
            // A refund and a smaller year take no seat from anybody, so used above paid is
            // an expected state after either in the running period and a fault otherwise.
            'organization_licences_oversold' => OrganizationSubscription::query()
                ->whereColumn('seats_used', '>', 'seats_paid')
                ->whereDoesntHave('entries', fn (Builder $entries) => $entries
                    ->where(fn (Builder $changed) => $changed
                        ->where(fn (Builder $reversed) => $reversed
                            ->where('organization_licence_entries.status', OrganizationLicenceEntry::STATUS_REVERSED)
                            ->whereColumn('organization_licence_entries.reversed_at', '>=', 'organization_subscriptions.current_period_starts_at'))
                        ->orWhere(fn (Builder $ended) => $ended
                            ->where('organization_licence_entries.ends_at', '<=', now())
                            ->whereColumn('organization_licence_entries.ends_at', '>=', 'organization_subscriptions.current_period_starts_at'))))
                ->count(),
            // A captured team payment that gave nothing and waits for our staff: its row is
            // held, or it has no row at all: the licence never started, the row could not be
            // written, the money came by bank and nothing says it was applied, or a release
            // without rows took it. Nothing but their decision takes it off.
            'organization_paid_without_active_licence' => Payment::query()
                ->where('status', 'paid')
                ->whereNotNull('organization_subscription_id')
                ->whereNotExists(fn ($entries) => $entries
                    ->select(DB::raw(1))
                    ->from('organization_licence_entries')
                    ->whereColumn('organization_licence_entries.payment_id', 'payments.id'))
                ->where(fn (Builder $deferred) => $deferred
                    ->whereHas('organizationSubscription', fn ($query) => $query
                        ->whereNull('current_period_starts_at'))
                    ->orWhere(fn (Builder $transfer) => $transfer
                        ->whereNull('payments.payment_intent_id')
                        ->whereNot(fn (Builder $before) => $before
                            ->whereNotNull('payments.note')
                            ->where('payments.note', 'like', Payment::LICENCE_GRANT_NOTE_PREFIX.'%')
                            ->whereDoesntHave('organizationSubscription.entries'))
                        ->whereNot(fn (Builder $applied) => $this->appliedBeforeRows($applied)))
                    ->orWhere(fn (Builder $sold) => $sold->paidAfterFirstRow())
                    ->orWhereHas('intent', fn ($query) => $query
                        ->where('status', 'paid')
                        ->whereNotNull('metadata->licence_activation_error')))
                ->count()
                + OrganizationLicenceEntry::query()
                    ->where('part', 1)
                    ->awaitingDecision()
                    ->count(),
            'organization_rows_left_by_refund' => OrganizationLicenceEntry::query()->leftByRefund()->count(),
            'organization_seats_used_drift' => $seatsUsedDrift,
            'organization_active_seats_without_mirror' => OrganizationMember::query()
                ->where('seat_status', SeatStatus::Active->value)
                ->where(function ($query): void {
                    $query->whereNull('subscription_id')
                        ->orWhereDoesntHave('subscription', fn ($sub) => $sub
                            ->whereIn('status', SubscriptionStatus::accessGrantingValues()));
                })
                ->count(),
            'organization_seats_missing_hold' => OrganizationMember::query()
                ->whereIn('seat_status', $seatConsuming)
                ->whereNull('held_seat_user_id')
                ->count(),
            'organization_released_seats_still_held' => OrganizationMember::query()
                ->whereNotIn('seat_status', $seatConsuming)
                ->whereNotNull('held_seat_user_id')
                ->count(),
            'seated_users_with_personal_subscription' => $seatedUsersWithPersonalSubscription,
            'organization_seat_subscriptions_auto_renewing' => Subscription::query()
                ->whereNotNull('organization_subscription_id')
                ->where('auto_renew', true)
                ->count(),
            // Rows that will refuse the moment they come due: the buyer reads "Auto-renew on"
            // over a charge `chargeRenewal()` cannot make, because it has no card or no amount
            // the buyer ever agreed to. Nothing counted this, which is how the admin plan change
            // left the flag standing over a cleared amount unnoticed.
            'locally_renewing_subscriptions_that_cannot_charge' => Subscription::query()
                ->where('auto_renew', true)
                ->whereNull('organization_subscription_id')
                ->whereNot(fn (Builder $providerManaged) => $providerManaged->providerManaged())
                ->where(function ($query): void {
                    $query->whereNull('payment_method_id')
                        ->orWhereNull('renewal_amount_minor')
                        ->orWhere('renewal_amount_minor', '<=', 0);
                })
                ->count(),
            'organizations_missing_address_labels' => Organization::query()
                ->where(function ($query): void {
                    $query->where('region_label', '')
                        ->orWhere('district_label', '');
                })
                ->count(),
            'organizations_with_foreign_district' => Organization::query()
                ->whereNotNull('district_id')
                ->whereNotExists(function ($query): void {
                    $query->select(DB::raw(1))
                        ->from('districts')
                        ->whereColumn('districts.id', 'organizations.district_id')
                        ->whereColumn('districts.region_id', 'organizations.region_id');
                })
                ->count(),
        ];
    }

    /**
     * A bank transfer an earlier release applied. It wrote `invoice.paid` in one transaction
     * with the licence, and beside it the reason when the licence could not take the money.
     *
     * @param  Builder<Payment>  $transfer
     * @return Builder<Payment>
     */
    private function appliedBeforeRows(Builder $transfer): Builder
    {
        $said = fn (string $action): \Closure => fn ($audit) => $audit
            ->selectRaw('1')
            ->from('organization_audit_logs')
            ->whereColumn('organization_audit_logs.organization_id', 'organization_invoices.organization_id')
            ->where('organization_audit_logs.action', $action)
            ->whereColumn('organization_audit_logs.context->invoice_id', 'organization_invoices.id');

        return $transfer
            ->where('payments.note', 'like', OrganizationInvoiceService::PAYMENT_NOTE_PREFIX.'%')
            ->whereExists(fn ($invoice) => $invoice
                ->selectRaw('1')
                ->from('organization_invoices')
                ->whereColumn('organization_invoices.organization_subscription_id', 'payments.organization_subscription_id')
                ->whereRaw('organization_invoices.number = SUBSTR(payments.note, ?)', [strlen(OrganizationInvoiceService::PAYMENT_NOTE_PREFIX) + 1])
                ->whereExists($said('invoice.paid'))
                ->whereNotExists($said('invoice.licence_activation_deferred')));
    }

    public function violations(int $staleMinutes = 30): array
    {
        return array_filter(
            $this->snapshot($staleMinutes),
            fn (int $value, string $key): bool => $value > 0 && $key !== 'manual_review_oldest_age_seconds',
            ARRAY_FILTER_USE_BOTH,
        );
    }
}
