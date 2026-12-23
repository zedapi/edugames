<?php

namespace App\Services\Billing;

use App\Models\Payment;
use App\Models\PaymentEvent;
use App\Models\Subscription;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Support\Collection;

final class SubscriptionQueue
{
    private const DISPLAY_MEMO = 'billing.subscription_chain.';

    /**
     * @return Collection<int, Subscription>
     */
    public static function rowsForUser(int $userId, bool $lock = false): Collection
    {
        $query = Subscription::query()
            ->with('plan:id,code,name,price_minor')
            ->where('user_id', $userId)
            ->inLocalQueue()
            ->orderBy('id');

        if ($lock) {
            $query->getQuery()->lockForUpdate();
        }

        return $query->get();
    }

    /**
     * @return Collection<int, Subscription>
     */
    public static function displayRows(int $userId): Collection
    {
        $attributes = request()->attributes;
        $key = self::DISPLAY_MEMO.$userId;

        if (! $attributes->has($key)) {
            $attributes->set($key, self::rowsForUser($userId));
        }

        return $attributes->get($key);
    }

    /**
     * @param  Collection<int, Subscription>|null  $rows
     * @return Collection<int, Subscription>
     */
    public static function queuedBehind(Subscription $row, ?CarbonInterface $end = null, bool $lock = false, ?Collection $rows = null): Collection
    {
        $rows ??= self::rowsForUser((int) $row->user_id, $lock);
        $cursor = $end ?? $row->effectivePeriodEndsAt();
        $seen = [(int) $row->getKey()];
        $chain = collect();

        while ($cursor !== null) {
            $next = $rows->first(fn (Subscription $candidate): bool => ! in_array((int) $candidate->getKey(), $seen, true)
                && $candidate->current_period_starts_at?->equalTo($cursor) === true);

            if (! $next instanceof Subscription) {
                break;
            }

            $chain->push($next);
            $seen[] = (int) $next->getKey();
            $cursor = $next->effectivePeriodEndsAt();
        }

        return $chain;
    }

    /**
     * @param  Collection<int, Subscription>|null  $rows
     * @return Collection<int, Subscription>
     */
    public static function shownBehind(Subscription $row, ?Collection $rows = null): Collection
    {
        return self::queuedBehind($row, rows: $rows)->reject(fn (Subscription $queued): bool => self::isZeroLength($queued))->values();
    }

    /**
     * @param  Collection<int, Subscription>|null  $rows
     */
    public static function coverageEnd(Subscription $row, ?Collection $rows = null): ?CarbonImmutable
    {
        $end = self::queuedBehind($row, rows: $rows)->last()?->effectivePeriodEndsAt() ?? $row->effectivePeriodEndsAt();

        return $end === null ? null : CarbonImmutable::instance($end);
    }

    /**
     * @param  Collection<int, Subscription>  $rows
     * @return array<int, CarbonImmutable|null>
     */
    public static function coverageEnds(Collection $rows): array
    {
        if ($rows->isEmpty()) {
            return [];
        }

        $queued = Subscription::query()
            ->whereIn('user_id', $rows->pluck('user_id')->unique()->values()->all())
            ->inLocalQueue()
            ->whereNotNull('current_period_starts_at')
            ->orderBy('id')
            ->get()
            ->groupBy('user_id');

        return $rows->mapWithKeys(fn (Subscription $row): array => [
            (int) $row->getKey() => self::coverageEnd($row, $queued->get($row->user_id, collect())),
        ])->all();
    }

    /**
     * @param  Collection<int, Subscription>|null  $rows
     */
    public static function head(Subscription $row, ?Collection $rows = null): Subscription
    {
        $rows ??= self::rowsForUser((int) $row->user_id);
        $head = $row;
        $seen = [(int) $row->getKey()];

        while ($head->current_period_starts_at !== null) {
            $start = $head->current_period_starts_at;
            $previous = $rows->last(fn (Subscription $candidate): bool => ! in_array((int) $candidate->getKey(), $seen, true)
                && $candidate->effectivePeriodEndsAt()?->equalTo($start) === true
                && $candidate->current_period_starts_at?->equalTo($start) !== true);

            if (! $previous instanceof Subscription) {
                break;
            }

            $head = $previous;
            $seen[] = (int) $previous->getKey();
        }

        return $head;
    }

    /**
     * @return list<array{subscription_id: int, from_start: ?string, from_end: ?string, to_start: ?string, to_end: ?string}>
     */
    public static function reflow(Subscription $row, ?CarbonInterface $oldEnd, ?CarbonInterface $newEnd, bool $lapsed = false): array
    {
        $now = CarbonImmutable::now();

        if ($oldEnd === null || $newEnd === null) {
            return [];
        }

        $elapsed = ! $oldEnd->greaterThan($now);

        if ($elapsed && ! ($lapsed && $newEnd->greaterThan($oldEnd) && $newEnd->greaterThan($now))) {
            return [];
        }

        $cursor = $newEnd->greaterThan($now) ? CarbonImmutable::instance($newEnd) : $now;
        $delta = $cursor->getTimestamp() - $oldEnd->getTimestamp();

        if ($delta === 0) {
            return [];
        }

        $moves = [];

        foreach (self::queuedBehind($row, $oldEnd, lock: true) as $queued) {
            $start = $queued->current_period_starts_at;
            $end = $queued->effectivePeriodEndsAt();

            if ($elapsed && $end?->greaterThan($now) !== true) {
                continue;
            }

            $attributes = [
                'current_period_starts_at' => $start?->copy()->addSeconds($delta),
                'current_period_ends_at' => $queued->current_period_ends_at?->copy()->addSeconds($delta),
                'ends_at' => $queued->ends_at?->copy()->addSeconds($delta),
            ];

            if ($start !== null && $queued->starts_at?->equalTo($start)) {
                $attributes['starts_at'] = $attributes['current_period_starts_at'];
            }

            $queued->forceFill($attributes)->save();
            self::movePaidPeriods((int) $queued->getKey(), $delta);
            $moves[] = [
                'subscription_id' => (int) $queued->getKey(),
                'from_start' => $start?->toDateTimeString(),
                'from_end' => $end?->toDateTimeString(),
                'to_start' => $queued->current_period_starts_at?->toDateTimeString(),
                'to_end' => $queued->effectivePeriodEndsAt()?->toDateTimeString(),
            ];
        }

        if ($moves !== []) {
            app(PaymentEventRecorder::class)->record(
                PaymentEvent::SUBSCRIPTION_QUEUE_REFLOWED,
                PaymentEvent::SEVERITY_WARNING,
                subscription: $row,
                context: ['moved' => $moves],
            );
        }

        return $moves;
    }

    private static function movePaidPeriods(int $subscriptionId, int $delta): void
    {
        $query = Payment::query()
            ->where('subscription_id', $subscriptionId)
            ->whereNotNull('period_starts_at');
        $query->getQuery()->lockForUpdate();
        $payments = $query->get(['id', 'period_starts_at', 'period_ends_at']);

        foreach ($payments as $payment) {
            Payment::query()->whereKey($payment->getKey())->update([
                'period_starts_at' => $payment->period_starts_at?->copy()->addSeconds($delta),
                'period_ends_at' => $payment->period_ends_at?->copy()->addSeconds($delta),
            ]);
        }
    }

    /**
     * @return list<array{subscription_id: int, from_start: ?string, from_end: ?string, to_start: ?string, to_end: ?string}>
     */
    public static function rowEnded(Subscription $row, ?CarbonInterface $oldStart, ?CarbonInterface $oldEnd): array
    {
        $now = CarbonImmutable::now();

        if ($oldEnd === null || ! $oldEnd->greaterThan($now)) {
            return [];
        }

        $moves = self::reflow($row, $oldEnd, $oldStart ?? $now);

        if ($oldStart === null || $oldStart->greaterThan($now)) {
            return $moves;
        }

        $renewer = self::rowsForUser((int) $row->user_id, lock: true)->first(fn (Subscription $candidate): bool => ! $candidate->is($row)
            && (bool) $candidate->auto_renew
            && $candidate->payment_method_id !== null
            && $candidate->current_period_ends_at?->equalTo($oldStart) === true);

        if (! $renewer instanceof Subscription) {
            return $moves;
        }

        app(PaymentEventRecorder::class)->record(
            PaymentEvent::RENEWAL_PERIOD_REANCHORED,
            PaymentEvent::SEVERITY_WARNING,
            subscription: $renewer,
            context: ['from_end' => $oldStart->toDateTimeString(), 'to' => $now->toDateTimeString(), 'reason' => 'covering_row_ended'],
        );
        $renewer->forceFill(['current_period_ends_at' => $now, 'ends_at' => $now])->save();

        return [...$moves, [
            'subscription_id' => (int) $renewer->getKey(),
            'from_start' => $renewer->current_period_starts_at?->toDateTimeString(),
            'from_end' => $oldStart->toDateTimeString(),
            'to_start' => $renewer->current_period_starts_at?->toDateTimeString(),
            'to_end' => $now->toDateTimeString(),
        ]];
    }

    /**
     * @param  Collection<int, Subscription>|null  $rows
     * @return list<array{plan_id: int, plan_name: ?string, ends_at: ?CarbonImmutable}>
     */
    public static function planRuns(Subscription $row, ?Collection $rows = null): array
    {
        $end = $row->effectivePeriodEndsAt();
        $runs = [[
            'plan_id' => (int) $row->plan_id,
            'plan_name' => $row->plan?->name,
            'ends_at' => $end === null ? null : CarbonImmutable::instance($end),
        ]];

        foreach (self::shownBehind($row, $rows) as $queued) {
            $queuedEnd = $queued->effectivePeriodEndsAt();
            $last = array_key_last($runs);

            if ((int) $queued->plan_id === $runs[$last]['plan_id']) {
                $runs[$last]['ends_at'] = $queuedEnd === null ? null : CarbonImmutable::instance($queuedEnd);

                continue;
            }

            $runs[] = [
                'plan_id' => (int) $queued->plan_id,
                'plan_name' => $queued->plan?->name,
                'ends_at' => $queuedEnd === null ? null : CarbonImmutable::instance($queuedEnd),
            ];
        }

        return $runs;
    }

    public static function isZeroLength(Subscription $row): bool
    {
        $start = $row->current_period_starts_at;
        $end = $row->effectivePeriodEndsAt();

        return $start !== null && $end !== null && $start->equalTo($end);
    }
}
