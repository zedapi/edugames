<?php

namespace App\Services\Media;

use Closure;
use Illuminate\Support\Sleep;

class CdnTimeBudget
{
    private const DEFAULT_WEB_SECONDS = 45;

    private const SMALLEST_TIMEOUT_SECONDS = 0.1;

    private ?float $deadline = null;

    /**
     * @param  (Closure(): float)|null  $clock
     */
    public function __construct(
        private ?float $seconds = null,
        private readonly ?Closure $clock = null,
    ) {}

    public static function webSeconds(): int
    {
        $seconds = (int) config('edugames.media.cdn.web_budget_seconds', self::DEFAULT_WEB_SECONDS);

        return $seconds > 0 ? $seconds : self::DEFAULT_WEB_SECONDS;
    }

    public static function lockSeconds(): int
    {
        return self::webSeconds() + 5;
    }

    /** @phpstan-impure */
    public function spent(): bool
    {
        $remaining = $this->remaining();

        return $remaining !== null && $remaining < self::SMALLEST_TIMEOUT_SECONDS;
    }

    public function timeout(int $configured): float|int
    {
        $remaining = $this->remaining();

        if ($remaining === null) {
            return $configured;
        }

        $remaining = max(self::SMALLEST_TIMEOUT_SECONDS, $remaining);

        return $configured > 0 ? min($configured, $remaining) : $remaining;
    }

    public function pause(int $milliseconds): void
    {
        Sleep::usleep((int) (min($milliseconds / 1000, $this->remaining() ?? INF) * 1_000_000));
    }

    /**
     * @template TResult
     *
     * @param  Closure(): TResult  $callback
     * @return TResult
     */
    public function within(int $seconds, Closure $callback): mixed
    {
        $remaining = $this->remaining();
        $previous = [$this->seconds, $this->deadline];

        if ($remaining === null || $remaining > $seconds) {
            $this->seconds = $seconds;
            $this->deadline = $remaining === null ? null : $this->now() + $seconds;
        }

        try {
            return $callback();
        } finally {
            [$this->seconds, $this->deadline] = $previous;
        }
    }

    private function remaining(): ?float
    {
        if ($this->seconds === null) {
            return null;
        }

        $this->deadline ??= $this->now() + $this->seconds;

        return max(0.0, $this->deadline - $this->now());
    }

    private function now(): float
    {
        return $this->clock === null ? hrtime(true) / 1e9 : ($this->clock)();
    }
}
