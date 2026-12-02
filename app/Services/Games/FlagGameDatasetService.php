<?php

namespace App\Services\Games;

use Illuminate\Support\Arr;
use Locale;

class FlagGameDatasetService
{
    private const SUPPORTED_LOCALES = ['uz', 'ru', 'en', 'de', 'es'];

    private const NAME_OVERRIDES = [
        'xk' => [
            'uz' => 'Kosovo',
            'ru' => 'Косово',
            'en' => 'Kosovo',
            'de' => 'Kosovo',
            'es' => 'Kosovo',
        ],
    ];

    private ?array $cache = null;

    /**
     * @return array<int, array{code:string,image:string,name:string}>
     */
    public function forLocale(string $locale): array
    {
        $normalized = in_array($locale, self::SUPPORTED_LOCALES, true) ? $locale : 'en';

        return array_map(function (string $code) use ($normalized): array {
            return [
                'code' => $code,
                'image' => asset(sprintf('assets/free-games/flags/flags/%s.svg', $code)),
                'name' => $this->localizedName($code, $normalized),
            ];
        }, $this->raw());
    }

    /**
     * @return array<int, int>
     */
    public function questionCounts(): array
    {
        $total = count($this->raw());
        $configured = array_values(array_filter(
            array_map('intval', (array) config('games.free_games.flags.question_counts', [20, 30, 50, 200])),
            static fn (int $count): bool => $count > 0 && $count <= $total,
        ));

        return $configured !== [] ? $configured : [min(20, max(1, $total))];
    }

    private function localizedName(string $code, string $locale): string
    {
        $override = Arr::get(self::NAME_OVERRIDES, sprintf('%s.%s', $code, $locale))
            ?: Arr::get(self::NAME_OVERRIDES, sprintf('%s.en', $code));

        if (is_string($override) && $override !== '') {
            return $override;
        }

        $name = class_exists(Locale::class)
            ? trim((string) Locale::getDisplayRegion('-'.strtoupper($code), $locale))
            : '';

        if ($name !== '') {
            return $name;
        }

        $fallback = class_exists(Locale::class)
            ? trim((string) Locale::getDisplayRegion('-'.strtoupper($code), 'en'))
            : '';

        return $fallback !== '' ? $fallback : strtoupper($code);
    }

    /**
     * @return array<int, string>
     */
    private function raw(): array
    {
        if (is_array($this->cache)) {
            return $this->cache;
        }

        $data = require resource_path('data/flags/countries.php');
        $codes = is_array($data) ? array_values(array_filter(array_map(
            static fn ($value): string => strtolower(trim((string) $value)),
            $data,
        ))) : [];

        return $this->cache = $codes;
    }
}
