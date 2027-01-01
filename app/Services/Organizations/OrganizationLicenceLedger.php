<?php

namespace App\Services\Organizations;

use App\Enums\OrganizationSubscriptionStatus;
use App\Enums\PaymentStatus;
use App\Models\Organization;
use App\Models\OrganizationLicenceEntry;
use App\Models\OrganizationSubscription;
use App\Models\Payment;
use App\Models\Plan;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use WeakMap;

/**
 * Owns the rows that say what each payment and each grant gave, and is the only writer of
 * `seats_paid`, `current_period_starts_at`, `current_period_ends_at` and `ends_at`. Every
 * method that writes expects the licence locked by the caller.
 */
class OrganizationLicenceLedger
{
    /** @var WeakMap<OrganizationSubscription, true> */
    private WeakMap $held;

    public function __construct()
    {
        $this->held = new WeakMap;
    }

    /**
     * Rows of a licence locked by the caller are read with a lock as well: a plain read
     * answers from the moment the transaction began and would miss the act it waited for.
     */
    public function hold(OrganizationSubscription $locked): OrganizationSubscription
    {
        $this->held[$locked] = true;

        return $locked;
    }

    /**
     * Applied rows in the order they begin. Time the columns hold and no row covers is read
     * as one more period: a licence without rows is exactly that one period, and so is a
     * year sold by a release that did not write rows yet. A row whose money is back with
     * the payer gives nothing.
     *
     * @return Collection<int, OrganizationLicenceEntry>
     */
    public function applied(OrganizationSubscription $licence): Collection
    {
        $entries = $this->stored($licence);
        $uncovered = $this->uncoveredPeriod($licence, $entries);
        $counted = $this->counted($entries);

        return $uncovered === null ? $counted : $this->ordered($counted->concat([$uncovered]));
    }

    public function rowLeftByRefund(OrganizationSubscription $licence): ?OrganizationLicenceEntry
    {
        return $this->stored($licence)->first(fn (OrganizationLicenceEntry $entry): bool => $entry->isLeftByRefund());
    }

    /**
     * @param  Collection<int, OrganizationLicenceEntry>  $entries
     * @return Collection<int, OrganizationLicenceEntry>
     */
    private function counted(Collection $entries): Collection
    {
        return $entries->reject(fn (OrganizationLicenceEntry $entry): bool => $entry->isLeftByRefund())->values();
    }

    public function termAt(OrganizationSubscription $licence, Carbon $moment): LicenceTerm
    {
        return $this->term($this->applied($licence), $moment);
    }

    /**
     * @param  Collection<int, OrganizationLicenceEntry>  $entries
     */
    public function term(Collection $entries, Carbon $moment): LicenceTerm
    {
        $periods = $entries->where('kind', OrganizationLicenceEntry::KIND_PERIOD);
        $period = $periods->last(fn (OrganizationLicenceEntry $entry): bool => $entry->covers($moment));
        $added = $entries->filter(fn (OrganizationLicenceEntry $entry): bool => $entry->kind === OrganizationLicenceEntry::KIND_SEATS
            && $entry->covers($moment));
        $endsAt = $period?->ends_at?->copy();

        foreach ($periods as $later) {
            if ($endsAt !== null
                && $later->starts_at?->lessThanOrEqualTo($endsAt)
                && $later->ends_at?->greaterThan($endsAt)) {
                $endsAt = $later->ends_at->copy();
            }
        }

        return new LicenceTerm(
            period: $period,
            next: $periods->first(fn (OrganizationLicenceEntry $entry): bool => $entry->starts_at?->greaterThan($moment) === true),
            seats: (int) $period?->seats + (int) $added->sum('seats'),
            totalPriceMinor: (int) $period?->total_price_minor + (int) $added->sum('total_price_minor'),
            endsAt: $endsAt,
        );
    }

    /**
     * The most seats held at one moment since just before the running period began. A row
     * taken back held its seats until then.
     */
    public function mostSeatsHeld(OrganizationSubscription $licence, Carbon $now): int
    {
        $takenBack = $licence->entries
            ->where('status', OrganizationLicenceEntry::STATUS_REVERSED)
            ->map(fn (OrganizationLicenceEntry $entry): OrganizationLicenceEntry => (clone $entry)->forceFill([
                'ends_at' => collect([$entry->ends_at, $entry->reversed_at])->filter()->min(),
            ]));
        $held = $this->ordered($this->applied($licence)->concat($takenBack));
        $since = $licence->current_period_starts_at?->copy()->subSecond() ?? $now;

        return (int) $held
            ->pluck('starts_at')
            ->filter(fn (?Carbon $startsAt): bool => $startsAt?->between($since, $now) === true)
            ->push($since, $now)
            ->max(fn (Carbon $moment): int => $this->term($held, $moment)->seats);
    }

    /**
     * `$returned` is a payment being refunded by the caller: its row is written with it, so
     * the refund finds what to take back.
     */
    public function adopt(OrganizationSubscription $locked, ?Payment $returned = null): ?OrganizationLicenceEntry
    {
        $uncovered = $this->unwritten($locked);

        if ($uncovered !== null) {
            $uncovered->payment_id = $this->paymentOfGrant($locked, $uncovered, $returned)?->getKey();
            $uncovered->save();
        }

        $locked->unsetRelation('entries');

        return $uncovered;
    }

    public function unwritten(OrganizationSubscription $licence): ?OrganizationLicenceEntry
    {
        return $this->applied($licence)->first(fn (OrganizationLicenceEntry $entry): bool => ! $entry->exists);
    }

    /**
     * Money entered by hand for a licence before it had rows, and held by no row yet.
     *
     * @return Collection<int, Payment>
     */
    public function paymentsWithoutRow(OrganizationSubscription $licence, ?Payment $returned = null): Collection
    {
        return Payment::query()
            ->where('organization_subscription_id', $licence->getKey())
            ->where('note', Payment::LICENCE_GRANT_NOTE_PREFIX.$licence->getKey())
            ->where(fn (Builder $payments) => $payments
                ->where('status', PaymentStatus::Paid->value)
                ->when($returned !== null, fn (Builder $either) => $either->orWhere('id', $returned?->getKey())))
            ->whereDoesntHave('licenceEntries')
            ->orderBy('id')
            ->get()
            ->toBase();
    }

    /**
     * @return Collection<int, Payment>
     */
    public function paidWithoutRow(OrganizationSubscription $licence): Collection
    {
        return Payment::query()
            ->where('organization_subscription_id', $licence->getKey())
            ->where('status', PaymentStatus::Paid->value)
            ->whereDoesntHave('licenceEntries')
            ->orderBy('id')
            ->get()
            ->toBase();
    }

    /**
     * The one payment of the first period our staff gave. Two of them, or more money than
     * the row costs, is for a person to look at, so none is taken.
     */
    public function paymentOfGrant(OrganizationSubscription $licence, OrganizationLicenceEntry $first, ?Payment $returned = null): ?Payment
    {
        if ($first->granted_by_admin_id === null
            || $licence->entries()->where('status', '!=', OrganizationLicenceEntry::STATUS_DEFERRED)->exists()) {
            return null;
        }

        $payments = $this->paymentsWithoutRow($licence, $returned);
        $payment = $payments->first();

        return $payments->count() === 1 && (int) $payment?->amount_minor <= $first->priceMinor($licence->plan?->duration_months)
            ? $payment
            : null;
    }

    /**
     * When a paid order did not store its ends, it was priced to the end the licence had
     * at that moment. Null means that end can no longer be told.
     */
    public function endKnownAt(OrganizationSubscription $licence, Carbon $moment): ?Carbon
    {
        $known = $this->applied($licence)->filter(fn (OrganizationLicenceEntry $entry): bool => $entry->reason === OrganizationLicenceEntry::REASON_ADOPTED
            ? $entry->starts_at?->lessThanOrEqualTo($moment) === true
            : $entry->applied_at?->lessThanOrEqualTo($moment) === true);

        return $this->term($known, $moment)->endsAt;
    }

    public function recordPeriod(
        OrganizationSubscription $locked,
        LicenceOrder $order,
        Carbon $startsAt,
        ?OrganizationLicenceEntry $held = null,
        ?int $decidedByAdminId = null,
    ): OrganizationLicenceEntry {
        return $this->store($locked, $order, [
            'seats' => $order->seats,
            'months' => $order->months,
            'total_price_minor' => (int) $order->totalMinor,
            'starts_at' => $startsAt,
            'ends_at' => $startsAt->copy()->addMonthsNoOverflow(max(1, $order->months)),
            'status' => OrganizationLicenceEntry::STATUS_APPLIED,
            'reason' => null,
            'applied_at' => now(),
            'decided_by_admin_id' => $decidedByAdminId,
        ], $held);
    }

    /**
     * @param  array{seats: int, ends_at: Carbon|null, total_minor: int}  $part
     */
    public function recordSeats(
        OrganizationSubscription $locked,
        LicenceOrder $order,
        array $part,
        int $number,
        Carbon $startsAt,
        ?OrganizationLicenceEntry $held = null,
        ?int $decidedByAdminId = null,
    ): OrganizationLicenceEntry {
        return $this->store($locked, $order, [
            'part' => $number,
            'seats' => $part['seats'],
            'total_price_minor' => $part['total_minor'],
            'starts_at' => $startsAt,
            'ends_at' => $part['ends_at'],
            'status' => OrganizationLicenceEntry::STATUS_APPLIED,
            'reason' => null,
            'applied_at' => now(),
            'decided_by_admin_id' => $decidedByAdminId,
        ], $held);
    }

    public function defer(OrganizationSubscription $locked, LicenceOrder $order, string $reason): void
    {
        if ($order->kind === OrganizationLicenceEntry::KIND_PERIOD) {
            $this->store($locked, $order, [
                'seats' => $order->seats,
                'months' => $order->months,
                'total_price_minor' => (int) $order->totalMinor,
                'status' => OrganizationLicenceEntry::STATUS_DEFERRED,
                'reason' => $reason,
            ]);

            return;
        }

        $parts = $order->parts ?? [['seats' => $order->seats, 'ends_at' => null, 'total_minor' => (int) $order->totalMinor]];

        foreach ($parts as $index => $part) {
            $this->store($locked, $order, [
                'part' => $index + 1,
                'seats' => $part['seats'],
                'total_price_minor' => $part['total_minor'],
                'ends_at' => $part['ends_at'],
                'status' => OrganizationLicenceEntry::STATUS_DEFERRED,
                'reason' => $reason,
            ]);
        }
    }

    public function reverse(OrganizationLicenceEntry $entry, string $reason, ?int $decidedByAdminId = null): void
    {
        $entry->forceFill([
            'status' => OrganizationLicenceEntry::STATUS_REVERSED,
            'reason' => $reason,
            'reversed_at' => now(),
            'decided_by_admin_id' => $decidedByAdminId ?? $entry->decided_by_admin_id,
        ])->save();
    }

    /**
     * The one place the licence columns are written from the rows, so `adopt()` runs before
     * the act that changes a row. A licence whose rows cover nothing at this moment keeps
     * its columns as the record of what it was.
     */
    public function writeColumns(OrganizationSubscription $locked, Carbon $moment): LicenceTerm
    {
        $locked->unsetRelation('entries');
        $term = $this->term($this->counted($this->stored($locked)), $moment);

        if ($term->period === null) {
            return $term;
        }

        $locked->forceFill([
            'usage_period_starts_at' => $locked->usagePeriodAnchor() ?: $term->period->starts_at,
            'seats_paid' => $term->seats,
            'unit_price_minor' => $term->period->unit_price_minor,
            'total_price_minor' => $term->totalPriceMinor,
            'duration_months' => $term->period->months ?: $locked->duration_months,
            'current_period_starts_at' => $term->period->starts_at,
            'current_period_ends_at' => $term->endsAt,
            'ends_at' => $term->endsAt,
        ])->save();

        return $term;
    }

    public function differsFromColumns(OrganizationSubscription $licence, LicenceTerm $term): bool
    {
        $startsAt = $term->period?->starts_at;

        // `covers()` picks a period by both its dates, so either is absent only without one.
        if ($startsAt === null || $term->endsAt === null) {
            return false;
        }

        return (int) $licence->seats_paid !== $term->seats
            || $licence->current_period_starts_at?->equalTo($startsAt) !== true
            || $licence->current_period_ends_at?->equalTo($term->endsAt) !== true;
    }

    /**
     * A licence that gives nothing yet carries the figures of the order being made, so the
     * figures of an earlier term never stand on a pending row.
     *
     * @param  array<string, mixed>  $quote
     */
    public function quotePending(Organization $organization, ?OrganizationSubscription $existing, Plan $plan, array $quote, string $channel): OrganizationSubscription
    {
        $figures = [
            'plan_id' => $plan->getKey(),
            'status' => OrganizationSubscriptionStatus::Pending->value,
            'seats_paid' => (int) $quote['seats'],
            'unit_price_minor' => (int) $quote['unit_price_minor'],
            'total_price_minor' => (int) $quote['total_gross_minor'],
            'currency' => (string) $quote['currency'],
            'billing_period' => (string) ($plan->billing_period ?: 'yearly'),
            'duration_months' => max(1, (int) $plan->duration_months),
            'purchase_channel' => $channel,
        ];

        if ($existing instanceof OrganizationSubscription) {
            $existing->forceFill($figures)->save();

            return $existing->refresh();
        }

        return OrganizationSubscription::query()->create($figures + [
            'organization_id' => $organization->getKey(),
            'active_organization_id' => null,
            'seats_used' => 0,
        ]);
    }

    /**
     * @return Collection<int, OrganizationLicenceEntry>
     */
    private function stored(OrganizationSubscription $licence): Collection
    {
        $held = isset($this->held[$licence]);

        return $this->ordered(! $held && $licence->relationLoaded('entries')
            ? $licence->entries->where('status', OrganizationLicenceEntry::STATUS_APPLIED)
            : $licence->entries()
                ->with('payment:id,status,note')
                ->where('status', OrganizationLicenceEntry::STATUS_APPLIED)
                ->when($held, fn ($entries) => $entries->lockForUpdate())
                ->get());
    }

    /**
     * @param  Collection<int, OrganizationLicenceEntry>  $entries
     * @return Collection<int, OrganizationLicenceEntry>
     */
    private function ordered(Collection $entries): Collection
    {
        return $entries
            ->sortBy(fn (OrganizationLicenceEntry $entry): array => [(int) $entry->starts_at?->getTimestamp(), (int) $entry->getKey()])
            ->values();
    }

    /**
     * @param  Collection<int, OrganizationLicenceEntry>  $entries
     */
    private function uncoveredPeriod(OrganizationSubscription $licence, Collection $entries): ?OrganizationLicenceEntry
    {
        $endsAt = $licence->current_period_ends_at;
        $begins = $licence->current_period_starts_at;

        if (! $licence->grantsAccess() || $endsAt === null) {
            return null;
        }

        $coveredUntil = $entries
            ->where('kind', OrganizationLicenceEntry::KIND_PERIOD)
            ->reject(fn (OrganizationLicenceEntry $entry): bool => $entry->isLeftByRefund()
                && $begins !== null
                && $entry->starts_at?->lessThan($begins) === true)
            ->max('ends_at');

        if ($coveredUntil instanceof Carbon && $endsAt->lessThanOrEqualTo($coveredUntil)) {
            return null;
        }

        $startsAt = $begins ?: $licence->starts_at ?: $licence->created_at;

        if ($coveredUntil instanceof Carbon && ($startsAt === null || $startsAt->lessThan($coveredUntil))) {
            $startsAt = $coveredUntil;
        }

        return new OrganizationLicenceEntry([
            'organization_subscription_id' => (int) $licence->getKey(),
            'kind' => OrganizationLicenceEntry::KIND_PERIOD,
            'part' => 1,
            'granted_by_admin_id' => $licence->granted_by_admin_id,
            'seats' => (int) $licence->seats_paid,
            'months' => (int) $licence->duration_months,
            'unit_price_minor' => (int) $licence->unit_price_minor,
            'total_price_minor' => (int) $licence->total_price_minor,
            'starts_at' => $startsAt,
            'ends_at' => $endsAt,
            'status' => OrganizationLicenceEntry::STATUS_APPLIED,
            'reason' => OrganizationLicenceEntry::REASON_ADOPTED,
            'applied_at' => $startsAt,
        ]);
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function store(OrganizationSubscription $locked, LicenceOrder $order, array $attributes, ?OrganizationLicenceEntry $held = null): OrganizationLicenceEntry
    {
        $entry = $held ?? new OrganizationLicenceEntry([
            'organization_subscription_id' => (int) $locked->getKey(),
            'kind' => $order->kind,
            'part' => 1,
            'payment_id' => $order->paymentId,
            'organization_invoice_id' => $order->invoiceId,
            'granted_by_admin_id' => $order->adminId,
            'grant_key' => $order->grantKey,
            'unit_price_minor' => (int) $order->unitPriceMinor,
        ]);

        $entry->forceFill($attributes)->save();
        $locked->unsetRelation('entries');

        return $entry;
    }
}
