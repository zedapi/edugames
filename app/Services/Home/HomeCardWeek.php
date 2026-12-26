<?php

namespace App\Services\Home;

use Carbon\CarbonImmutable;

final class HomeCardWeek
{
    private const DAYS = 7;

    public function __construct(private readonly HomeCardDeal $deal) {}

    /**
     * @param  array<string, array<string, list<string>>>  $pools
     * @param  array<string, mixed>  $offered
     * @param  list<string>  $substitutes
     * @return array{cards: list<array{key: string, set: string|null}>, substitutions: list<string>}
     */
    public function deal(array $pools, array $offered, array $substitutes, string $browserHash, string $day): array
    {
        $weekday = CarbonImmutable::parse($day)->dayOfWeekIso;
        $dealOn = fn (int $number, array $seen): array => $this->deal->deal(
            $pools,
            $offered,
            $substitutes,
            $this->seed($browserHash, HomeCardContext::dayAfter($day, $number - $weekday)),
            $seen,
        );
        $seen = [];

        for ($number = 1; $number < $weekday; $number++) {
            $seen = array_replace($seen, $this->shown($dealOn($number, $seen), $number));
        }

        if ($weekday === self::DAYS) {
            $nextMonday = self::DAYS + 1;
            $seen = array_replace($seen, $this->shown($dealOn($nextMonday, []), $nextMonday));
        }

        return $dealOn($weekday, $seen);
    }

    private function seed(string $browserHash, string $day): string
    {
        return hash('sha256', 'home-cards|deal|'.$browserHash.'|'.$day);
    }

    /**
     * @param  array{cards: list<array{key: string, set: string|null}>, substitutions: list<string>}  $dealt
     * @return array<string, int>
     */
    private function shown(array $dealt, int $number): array
    {
        return array_fill_keys(array_filter(array_column($dealt['cards'], 'set')), $number);
    }
}
