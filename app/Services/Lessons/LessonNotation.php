<?php

namespace App\Services\Lessons;

use App\Support\LessonMeasures;

final readonly class LessonNotation
{
    public const BASE = 'uz';

    public const LANGUAGES = ['uz', 'ru', 'en', 'de', 'es'];

    public const REMAINDER = '\(qold\.\s*(\d+)\)';

    private const SCHOOL = ['mm' => 'mm', 'cm' => 'cm', 'm' => 'm', 'km' => 'km', 'g' => 'g', 'kg' => 'kg', 'min' => 'min', 'soat' => 'h'];

    private const SETTINGS = [
        'uz' => ['·', ':', false, '(qold. %d)', null, true, null],
        'ru' => ['·', ':', false, '(ост. %d)', ['mm' => 'мм', 'cm' => 'см', 'dm' => 'дм', 'm' => 'м', 'km' => 'км', 'g' => 'г', 'kg' => 'кг', 'min' => 'мин', 'soat' => 'ч'], true, null],
        'en' => ['×', '÷', true, 'R %d', self::SCHOOL, false, 999],
        'de' => ['·', ':', true, 'Rest %d', self::SCHOOL, false, 999],
        'es' => ['×', '÷', true, '(residuo %d)', self::SCHOOL, false, 999],
    ];

    /**
     * @param  array<string, string>  $units
     */
    private function __construct(
        public string $language,
        public string $times,
        public string $divide,
        public bool $timesFirst,
        public string $remainder,
        public array $units,
        public bool $quarters,
        public ?int $largest,
    ) {}

    public static function of(string $language): self
    {
        $language = isset(self::SETTINGS[$language]) ? $language : self::BASE;
        [$times, $divide, $timesFirst, $remainder, $units, $quarters, $largest] = self::SETTINGS[$language];
        $units ??= array_combine(LessonMeasures::names(), LessonMeasures::names());

        foreach (['mm', 'cm', 'dm', 'm'] as $length) {
            if (isset($units[$length])) {
                $units["{$length}²"] = "{$units[$length]}²";
            }
        }

        return new self($language, $times, $divide, $timesFirst, $remainder, $units, $quarters, $largest);
    }

    /**
     * @return list<string>
     */
    public function foreignUnits(): array
    {
        $all = array_merge(...array_map(fn (string $language): array => array_values(self::of($language)->units), self::LANGUAGES));

        return array_values(array_diff(array_unique($all), $this->units));
    }

    public function shown(string $text): string
    {
        $before = '[\d)?](?:\s?(?:'.self::either($this->units).'))?\K';

        return (string) preg_replace_callback_array([
            '/'.$before.'(\s*)·(\s*)(?=[\d(?])/u' => fn (array $found): string => $found[1].$this->times.$found[2],
            '/'.$before.' : (?=[\d(?])/u' => fn (): string => " {$this->divide} ",
            '/'.self::REMAINDER.'/u' => fn (array $found): string => sprintf($this->remainder, $found[1]),
        ], $text);
    }

    public function written(string $calculation): string
    {
        $calculation = $this->timesFirst
            ? (string) preg_replace('/(?<![:·] )(?<!\d)(\([^()]*\)|\d+) · (\d+)/u', '$2 · $1', $calculation)
            : $calculation;

        return $this->shown((string) preg_replace_callback(
            '/(?<=\d )('.self::either(array_keys($this->units)).')(?![\p{L}²])/u',
            fn (array $found): string => $this->units[$found[1]],
            $calculation,
        ));
    }

    public function canonical(string $calculation): string
    {
        $names = array_flip($this->units);

        return (string) preg_replace_callback(
            '/(?<=[\d?)])(\s*)('.self::either($this->units).')(?![\p{L}\p{N}\'²])/u',
            fn (array $found): string => $found[1].$names[$found[2]],
            $calculation,
        );
    }

    /**
     * @param  array<array-key, mixed>  $document
     * @return array<array-key, mixed>
     */
    public function document(array $document): array
    {
        foreach ($document as $key => $value) {
            $document[$key] = match (true) {
                $key === 'scene' => $value,
                is_array($value) => $this->document($value),
                is_string($value) => $this->shown($value),
                default => $value,
            };
        }

        return $document;
    }

    /**
     * @return array{times: string, divide: string, times_first: bool, units: object}
     */
    public function signs(): array
    {
        return [
            'times' => $this->times,
            'divide' => $this->divide,
            'times_first' => $this->timesFirst,
            'units' => (object) array_filter($this->units, fn (string $shown, string $name): bool => $shown !== $name, ARRAY_FILTER_USE_BOTH),
        ];
    }

    /**
     * @param  array<array-key, string>  $units
     */
    public static function either(array $units): string
    {
        usort($units, fn (string $first, string $second): int => mb_strlen($second) <=> mb_strlen($first));

        return implode('|', array_map(fn (string $unit): string => preg_quote($unit, '/'), $units));
    }
}
