<?php

namespace App\Services\Live;

use App\Models\LiveSession;

final class LiveShowMoment
{
    public const SITUATIONS = ['preparing', 'opening', 'short', 'playing', 'break', 'closing', 'over'];

    public const PAIR_SECONDS = 8;

    public const RESULT_SECONDS = 8;

    public const TABLE_SECONDS = 8;

    public const LONG_TABLE_SECONDS = 20;

    public const LONG_TABLE_AFTER = ['groups' => 12, 'knockout8' => 4];

    /**
     * @param  array{number: int, of: int, stage: string, left: string, right: string}|null  $match
     */
    private function __construct(
        public readonly string $situation,
        public readonly ?int $secondsLeft = null,
        public readonly ?array $match = null,
    ) {}

    public static function of(LiveSession $session): self
    {
        $plan = $session->show_plan;

        if ($plan === null || $session->first_frame_at === null) {
            return new self('preparing');
        }

        return self::at($plan, max(0, now()->getTimestamp() - $session->first_frame_at->getTimestamp()));
    }

    public static function secondsToTheEnd(LiveSession $session): ?int
    {
        if (! $session->isShow() || $session->show_plan === null || $session->first_frame_at === null) {
            return null;
        }

        $end = min($session->ends_at->getTimestamp(), $session->first_frame_at->getTimestamp() + (int) $session->show_plan['end_second']);

        return $end - now()->getTimestamp();
    }

    /**
     * @param  array<string, mixed>  $plan
     */
    public static function at(array $plan, int $second): self
    {
        $matches = $plan['matches'];

        if ($second >= $plan['end_second']) {
            return new self('over');
        }

        if ($matches === []) {
            return new self('short', $plan['end_second'] - $second);
        }

        if ($second >= $plan['final_second']) {
            return new self('closing', $plan['end_second'] - $second);
        }

        $pairs = array_map(fn (array $match): int => $match[0] - self::PAIR_SECONDS, $matches);
        $index = count(array_filter($pairs, fn (int $from): bool => $from <= $second)) - 1;

        if ($index < 0) {
            return new self('opening', $pairs[0] - $second);
        }

        $end = isset($pairs[$index + 1])
            ? $pairs[$index + 1] - self::tableAfter($plan['format'], $index + 1) - self::RESULT_SECONDS
            : $plan['final_second'];
        $match = [
            'number' => $index + 1,
            'of' => count($matches),
            'stage' => $matches[$index][1],
            'left' => $matches[$index][2],
            'right' => $matches[$index][3],
        ];

        return $second < $end
            ? new self('playing', $end - $second, $match)
            : new self('break', $pairs[$index + 1] - $second, $match);
    }

    private static function tableAfter(string $format, int $played): int
    {
        return (self::LONG_TABLE_AFTER[$format] ?? null) === $played ? self::LONG_TABLE_SECONDS : self::TABLE_SECONDS;
    }
}
