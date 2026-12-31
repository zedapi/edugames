<?php

namespace App\Services\Live;

use App\Models\LiveSession;
use Illuminate\Support\Carbon;

final class LiveShow
{
    public const CHARACTERS = ['sage', 'counter', 'steady', 'watcher', 'stubborn', 'lucky', 'swift', 'hasty'];

    public const STAGES = ['a', 'b', 'q', 's', 'f'];

    public const MATCHES = ['groups' => 15, 'knockout8' => 7, 'knockout4' => 3, 'none' => 0];

    public const LENGTHS = [15 => 11, 30 => 24, 45 => 42];

    public const PLAN_BYTES = 2048;

    private const PLACES = ['groups' => [5, 3, 1], 'knockout8' => [5, 3, 1], 'knockout4' => [3, 1, 0], 'none' => [0, 0, 0]];

    private const TIMEZONE = 'Asia/Tashkent';

    private const APPROVAL_RECORD = 'realtime/live/show/questions/approved.json';

    private const APPROVED_FILES = [
        'realtime/live/show/questions/%s.json',
        'realtime/live/stage/show/words/%s.json',
        'realtime/live/stage/show/art/qr-%s.svg',
    ];

    /**
     * @return list<string>
     */
    public static function locales(): array
    {
        $configured = array_intersect(
            array_map(strval(...), array_keys((array) config('localization.enabled'))),
            (array) config('live.show_locales'),
        );
        $record = self::showFile(self::APPROVAL_RECORD);
        $approvals = is_file($record) ? (array) json_decode((string) file_get_contents($record), true) : [];

        return array_values(array_filter(
            $configured,
            fn (string $locale): bool => self::matchesApproval($locale, $approvals[$locale] ?? null),
        ));
    }

    private static function matchesApproval(string $locale, mixed $approval): bool
    {
        if (! is_string($approval['digest'] ?? null) || ! is_array($approval['struck'] ?? null)) {
            return false;
        }

        $hashes = '';

        foreach (self::APPROVED_FILES as $file) {
            $path = self::showFile(sprintf($file, $locale));

            if (! is_file($path)) {
                return false;
            }

            $hashes .= hash_file('sha256', $path, true);
        }

        return hash_equals($approval['digest'], hash('sha256', $hashes.json_encode($approval['struck'])));
    }

    private static function showFile(string $path): string
    {
        return config('live.show_root').'/'.$path;
    }

    /**
     * @return array{seed: string, points: array<string, int>, cursor: array{easy: int, medium: int}}
     */
    public static function setup(string $locale, Carbon $startsAt): array
    {
        return [
            'seed' => bin2hex(random_bytes(16)),
            'points' => self::pointsOfTheMonth($startsAt),
            'cursor' => self::nextQuestions($locale),
        ];
    }

    /**
     * @return array<string, int>
     */
    public static function pointsOfTheMonth(Carbon $moment): array
    {
        $month = $moment->copy()->setTimezone(self::TIMEZONE)->startOfMonth();
        $stored = fn (Carbon $limit): Carbon => $limit->copy()->setTimezone((string) config('app.timezone'));
        $points = array_fill_keys(self::CHARACTERS, 0);

        $plans = LiveSession::query()
            ->where('source', LiveSession::SOURCE_SHOW)
            ->whereNotNull('show_counted_at')
            ->where('starts_at', '>=', $stored($month))
            ->where('starts_at', '<', $stored($month->copy()->addMonth()))
            ->pluck('show_plan');

        foreach ($plans as $plan) {
            foreach (self::pointsOf((array) $plan) as $key => $gained) {
                $points[$key] += $gained;
            }
        }

        return $points;
    }

    /**
     * @param  array<string, mixed>  $plan
     * @return array<string, int>
     */
    private static function pointsOf(array $plan): array
    {
        [$first, $second, $third] = self::PLACES[$plan['format'] ?? 'none'];

        return $first === 0 ? [] : [
            $plan['champion'] => $first,
            $plan['finalist'] => $second,
            ...array_fill_keys($plan['half'], $third),
        ];
    }

    /**
     * @return array{easy: int, medium: int}
     */
    private static function nextQuestions(string $locale): array
    {
        $last = LiveSession::query()
            ->where('source', LiveSession::SOURCE_SHOW)
            ->where('locale', $locale)
            ->whereNotNull('show_plan')
            ->latest('id')
            ->first(['id', 'show_setup', 'show_plan']);

        return [
            'easy' => (int) ($last->show_setup['cursor']['easy'] ?? 0) + (int) ($last->show_plan['used'][0] ?? 0),
            'medium' => (int) ($last->show_setup['cursor']['medium'] ?? 0) + (int) ($last->show_plan['used'][1] ?? 0),
        ];
    }
}
