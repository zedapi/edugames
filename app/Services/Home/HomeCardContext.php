<?php

namespace App\Services\Home;

use Carbon\CarbonImmutable;

final class HomeCardContext
{
    public const DAY_FORMAT = 'Ymd';

    private const VALID_DAYS = 1;

    private const VISIT_VALID_DAYS = 2;

    /**
     * @param  list<array{0: string, 1: string}>  $cards
     * @param  list<string>  $substitutions
     */
    public function __construct(
        public readonly string $variant,
        public readonly string $day,
        public readonly string $locale,
        public readonly string $render,
        public readonly array $cards,
        public readonly array $substitutions,
    ) {}

    public static function today(): string
    {
        return now()->format(self::DAY_FORMAT);
    }

    public static function dayAfter(string $day, int $days): string
    {
        return CarbonImmutable::parse($day)->addDays($days)->format(self::DAY_FORMAT);
    }

    public function isExpired(string $today, bool $cardVisit): bool
    {
        return $today > self::dayAfter($this->day, $cardVisit ? self::VISIT_VALID_DAYS : self::VALID_DAYS);
    }

    public function cardKey(int $slot): string
    {
        return $this->cards[$slot - 1][0];
    }
}
