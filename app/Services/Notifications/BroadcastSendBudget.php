<?php

namespace App\Services\Notifications;

use Illuminate\Support\Facades\Cache;

/**
 * The two ceilings a broadcast run may not cross.
 *
 * Both are counted in the cache store rather than per worker, because the fan-out
 * runs across however many queue workers happen to be up; a per-process limit
 * would multiply by that number without anybody choosing it.
 *
 * The daily ceiling is the warm-up dial. One IP that has only ever sent
 * transactional volume does not get to send the whole list on day one: raise it
 * by roughly double a day and watch the deferral rate.
 */
class BroadcastSendBudget
{
    private const MINUTE_PREFIX = 'notifications.email.budget.minute.';

    private const DAY_PREFIX = 'notifications.email.budget.day.';

    public function perMinuteLimit(): int
    {
        return max(1, (int) config('edugames.notifications.email.per_minute', 60));
    }

    public function dailyLimit(): int
    {
        return max(1, (int) config('edugames.notifications.email.daily_limit', 500));
    }

    /**
     * Claim one send slot. Returns the seconds to wait when the answer is no, so
     * the caller releases the job back to the queue instead of dropping it.
     *
     * The slot is taken first and given back on a refusal, never read and then taken:
     * a read-then-write claim lets every worker that reads the same count below the
     * ceiling take a slot, so the day's dial is overshot by the number of workers that
     * happen to be up. That dial is the whole warm-up protection on an IP that has
     * never sent bulk, and nobody chose the worker count as its multiplier.
     */
    public function claim(): ?int
    {
        $now = now();
        $dayKey = self::DAY_PREFIX.$now->format('Y-m-d');

        if ($this->take($dayKey, 172800) > $this->dailyLimit()) {
            $this->giveBack($dayKey);

            return max(60, $now->copy()->addDay()->startOfDay()->diffInSeconds($now, absolute: true));
        }

        $minuteKey = self::MINUTE_PREFIX.$now->format('Y-m-d-H-i');

        if ($this->take($minuteKey, 120) > $this->perMinuteLimit()) {
            $this->giveBack($minuteKey);
            // The day's slot was taken before this one and the send is not happening,
            // so it goes back too — otherwise a rate-limited minute would eat the
            // daily ceiling without a single message leaving.
            $this->giveBack($dayKey);

            return max(1, 60 - (int) $now->format('s'));
        }

        return null;
    }

    public function sentToday(): int
    {
        return $this->countFor(self::DAY_PREFIX.now()->format('Y-m-d'));
    }

    public function remainingToday(): int
    {
        return max(0, $this->dailyLimit() - $this->sentToday());
    }

    private function countFor(string $key): int
    {
        return (int) Cache::get($key, 0);
    }

    /**
     * Takes one slot and returns the count including it. `add()` creates the counter
     * without disturbing an existing one and carries the window's own lifetime, so the
     * window never slides; `increment()` is then the atomic step and its return value is
     * this caller's own position in the window rather than a value somebody else can
     * have moved in between.
     */
    private function take(string $key, int $ttlSeconds): int
    {
        Cache::add($key, 0, $ttlSeconds);

        $taken = Cache::increment($key);

        // A store that cannot increment (a cache flush between the two calls) must read
        // as spent rather than as free: an unknown count is not a low one.
        return is_int($taken) ? $taken : PHP_INT_MAX;
    }

    private function giveBack(string $key): void
    {
        Cache::decrement($key);
    }
}
