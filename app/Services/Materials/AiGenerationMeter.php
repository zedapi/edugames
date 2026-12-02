<?php

namespace App\Services\Materials;

use App\Models\AiMaterialAttempt;
use Illuminate\Support\Facades\RateLimiter;

/**
 * The daily bounds are refused by the throttle middleware on the request and spent by the
 * job, so both writers must address one bucket and one window. ThrottleRequests hashes a
 * limit as md5($limiterName . $limit->key) and the first writer fixes the decay, so the key
 * and the remaining seconds are computed here and nowhere else.
 */
final class AiGenerationMeter
{
    public const LIMITER_NAME = 'materials.crossword.generate';

    public const ACCOUNT_PREFIX = 'materials.ai.generate.daily|';

    public const PLATFORM_KEY = 'materials.ai.generate.platform';

    public static function accountLimitKey(int|string $userId): string
    {
        return self::ACCOUNT_PREFIX.$userId;
    }

    public static function platformLimitKey(): string
    {
        return self::PLATFORM_KEY;
    }

    public static function bucket(string $limitKey): string
    {
        return md5(self::LIMITER_NAME.$limitKey);
    }

    /**
     * Mirrors AppServiceProvider's Limit::perMinutes($minutesLeftToday, ...) exactly: the
     * window closes at the end of the Tashkent day, which is the moment the refusal names.
     */
    public static function decaySeconds(): int
    {
        return max(1, (int) ceil(now()->diffInSeconds(now()->endOfDay()) / 60)) * 60;
    }

    // One ceiling for both readers: an env typo with no leading digit cap saturates the
    // parsed value to PHP_INT_MAX, which would drop the bound from the throttle and from
    // admission alike (SEC-15).
    public const LIMIT_CEILING = 1000000;

    public static function accountLimit(): int
    {
        return min(self::LIMIT_CEILING, max(1, (int) config('edugames.openai.daily_generation_limit', 40)));
    }

    public static function platformLimit(): int
    {
        return min(self::LIMIT_CEILING, max(1, (int) config('edugames.openai.daily_platform_limit', 400)));
    }

    /**
     * An attempt accepted just before midnight spends the new day's bucket, so the day's
     * in-flight term reaches back one sweep window rather than stopping at midnight.
     */
    private static function dayWindowStart(): \Illuminate\Support\Carbon
    {
        return now()->startOfDay()->subSeconds(AiGenerationConfig::maxWaitSeconds());
    }

    public function accountSpent(int|string $userId): int
    {
        return (int) RateLimiter::attempts(self::bucket(self::accountLimitKey($userId)));
    }

    public function platformSpent(): int
    {
        return (int) RateLimiter::attempts(self::bucket(self::platformLimitKey()));
    }

    /**
     * Spent once per attempt, by the job, only when the provider was actually dispatched.
     * The crossword generator may call the provider twice when its first key is refused,
     * so the increment is keyed on the attempt and not on the call.
     */
    public function spend(int|string $userId): void
    {
        $decay = self::decaySeconds();

        RateLimiter::increment(self::bucket(self::accountLimitKey($userId)), $decay);
        RateLimiter::increment(self::bucket(self::platformLimitKey()), $decay);
    }

    /**
     * OD-2's one-at-a-time rule is not scoped to a day: a row still unresolved across
     * midnight is one generation in flight, whichever day it was accepted on.
     */
    public function inFlightForUser(int $userId): int
    {
        return AiMaterialAttempt::query()
            ->where('user_id', $userId)
            ->whereIn('status', AiMaterialAttempt::IN_FLIGHT_STATUSES)
            ->count();
    }

    public function inFlightForPlatform(): int
    {
        return AiMaterialAttempt::query()
            ->whereIn('status', AiMaterialAttempt::IN_FLIGHT_STATUSES)
            ->where('created_at', '>=', self::dayWindowStart())
            ->count();
    }
}
