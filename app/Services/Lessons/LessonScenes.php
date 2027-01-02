<?php

namespace App\Services\Lessons;

use App\Support\MathsCalculation;
use InvalidArgumentException;
use TypeError;

final class LessonScenes
{
    public const LIVE = [
        'frame', 'blocks', 'line', 'bar',
        'share', 'ruler', 'scale', 'clock', 'places',
        'parts', 'hundred', 'grid', 'division', 'round',
    ];

    private const AT = ['int', 1, 40];

    private const NUMBER = ['int', 1, 99999];

    private const TIME = '/\A([1-9]|1[0-2]):[0-5][05]\z/';

    private const DECIMAL = ['code', '/\A0,(?!00?\z)[0-9]{1,2}\z/', 4];

    private const THING = ['one', ['apple', 'flower', 'walnut', 'candy']];

    private const FIELDS = [
        'frame' => [
            'a' => ['int', 1, 20],
            'b?' => ['int', 1, 10],
            'sign?' => ['one', ['+', '−']],
            'way?' => ['one', ['parts', 'ten']],
        ],
        'blocks' => [
            'a' => ['int', 1, 999],
            'b?' => ['int', 1, 999],
            'sign?' => ['one', ['+', '−']],
        ],
        'line' => [
            'min' => ['int', 0, 99999],
            'max' => ['int', 1, 99999],
            'tick' => ['int', 1, 10000],
            'label' => ['int', 1, 10000],
            'from' => ['int', 0, 99999],
            'jumps' => ['list', 1, 8, ['int', -99999, 99999]],
            'unit?' => ['text', 1, 8],
        ],
        'bar' => [
            'model' => ['one', ['parts', 'more', 'times']],
            'known?' => ['list', 1, 3, self::NUMBER],
            'whole?' => self::NUMBER,
            'a?' => self::NUMBER,
            'b?' => self::NUMBER,
            'by?' => self::NUMBER,
            'one?' => self::NUMBER,
            'times?' => ['int', 2, 10],
            'ask' => ['one', ['whole', 'part', 'second', 'both', 'by']],
            'names' => ['list', 2, 3, ['text', 1, 12]],
        ],
        'share' => [
            'total' => ['int', 4, 36],
            'plates' => ['int', 2, 6],
            'item' => self::THING,
        ],
        'ruler' => [
            'from' => ['int', 0, 10],
            'to' => ['int', 2, 12],
            'max' => ['int', 6, 12],
            'way' => ['one', ['zero', 'count']],
        ],
        'scale' => [
            'left' => ['list', 1, 3, ['weight']],
            'right' => ['list', 1, 3, ['weight']],
        ],
        'clock' => [
            'from' => ['code', self::TIME, 5],
            'to?' => ['code', self::TIME, 5],
            'ask?' => ['one', ['end']],
        ],
        'places' => [
            'big' => ['int', 1, 9],
            'small' => ['int', 0, 999],
            'units' => ['one', ['kg g', 'km m', 't kg']],
        ],
        'parts' => [
            'shape' => ['one', ['strip', 'circle']],
            'rows' => ['list', 1, 3, ['object', [
                'n' => ['int', 2, 12],
                'k' => ['int', 0, 12],
                'more?' => ['int', 1, 12],
                'less?' => ['int', 1, 12],
            ]]],
            'ask' => ['one', ['shade', 'compare', 'add', 'take']],
            'of?' => ['int', 2, 36],
            'item?' => self::THING,
        ],
        'hundred' => [
            'a' => self::DECIMAL,
            'b?' => self::DECIMAL,
        ],
        'grid' => [
            'w' => ['int', 1, 12],
            'h' => ['int', 1, 10],
            'show' => ['one', ['area', 'around']],
            'unit?' => ['one', ['cm', 'm', 'dm']],
        ],
        'division' => [
            'a' => ['int', 10, 9999],
            'b' => ['int', 2, 9],
        ],
        'round' => [
            'n' => ['int', 11, 99999],
            'to' => ['one', [10, 100, 1000]],
        ],
    ];

    private const BARS = [
        'parts' => ['whole' => ['known'], 'part' => ['known', 'whole']],
        'more' => ['second' => ['a', 'by'], 'both' => ['a', 'by'], 'by' => ['a', 'b']],
        'times' => ['second' => ['one', 'times'], 'both' => ['one', 'times']],
    ];

    /**
     * @return array<string, array<int, mixed>>
     */
    public function fields(string $type): array
    {
        return ['type' => ['one', [$type]], 'at?' => self::AT] + self::FIELDS[$type];
    }

    /**
     * @param  array<string, mixed>  $slide
     * @param  list<string>  $calculations
     * @return list<string>
     */
    public function problems(array $slide, array $calculations, string $at): array
    {
        $scene = $slide['scene'];
        $problems = match ($scene['type']) {
            'frame' => $this->pairProblems($scene, 20, $at, $this->wayProblems($scene, $at)),
            'blocks' => $this->pairProblems($scene, 999, $at),
            'line' => $this->lineProblems($scene, $at),
            'bar' => $this->barProblems($scene, $at),
            'share' => $this->shareProblems($scene, $at),
            'ruler' => $this->rulerProblems($scene, $at),
            'scale' => $this->scaleProblems($scene, $slide['kind'], $at),
            'clock' => $this->clockProblems($scene, $slide['kind'], $at),
            'parts' => $this->partsProblems($scene, $at),
            'round' => $scene['n'] % $scene['to'] === 0 ? ["{$at}.n: is round already"] : [],
            default => [],
        };

        if (isset($scene['at']) && $slide['kind'] !== 'explain') {
            $problems[] = "{$at}.at: is allowed only on an explain slide";
        }

        if ($problems !== [] || $calculations === [] || $scene['type'] === 'clock') {
            return $problems;
        }

        if (in_array($scene['type'], ['scale', 'places'], true)) {
            $shown = $this->calculated($scene);

            return $this->shows($calculations, $scene) ? [] : ["{$at}: no calculation on the slide is {$shown}"];
        }

        [$expressions, $result, $first] = $this->sense($scene);

        return $this->agrees($calculations, $expressions, $result, $first)
            ? [] : ["{$at}: no calculation on the slide is ".($expressions[0] ?? $result)];
    }

    /**
     * @param  array<string, mixed>  $scene
     */
    public function answer(array $scene, string $language = LessonNotation::BASE): string
    {
        return LessonNotation::of($language)->written($this->calculated($scene));
    }

    /**
     * @param  array<string, mixed>  $scene
     */
    private function calculated(array $scene): string
    {
        if ($scene['type'] === 'scale') {
            return implode(' ', $this->weighed($scene));
        }

        if ($scene['type'] === 'clock') {
            return $scene['from'].(isset($scene['to']) ? " → {$scene['to']}" : '');
        }

        if ($scene['type'] === 'places') {
            [$large, $little] = explode(' ', $scene['units']);

            return "{$scene['big']} {$large}".($scene['small'] > 0 ? " {$scene['small']} {$little}" : '').' = '.($scene['big'] * 1000 + $scene['small'])." {$little}";
        }

        [$expressions, $result] = $this->sense($scene);

        if (in_array($scene['type'], ['parts', 'hundred', 'grid', 'division', 'round'], true)) {
            return $result;
        }

        return ($expressions === [] ? '' : str_replace(['+', '−', '·', ':'], [' + ', ' − ', ' · ', ' : '], $expressions[0]).' = ').$result.(isset($scene['unit']) ? " {$scene['unit']}" : '');
    }

    /**
     * @param  array<string, mixed>  $scene
     * @return array{list<string>, int|string, int|null}
     */
    private function sense(array $scene): array
    {
        return match ($scene['type']) {
            'line' => [
                [$scene['from'].implode('', array_map(fn (int $jump): string => ($jump > 0 ? '+' : '−').abs($jump), $scene['jumps']))],
                $scene['from'] + array_sum($scene['jumps']),
                $scene['from'] + array_sum($scene['jumps']),
            ],
            'bar' => $this->barSense($scene),
            'share' => [["{$scene['total']}:{$scene['plates']}"], intdiv($scene['total'], $scene['plates']), $scene['total']],
            'ruler' => [["{$scene['to']}−{$scene['from']}"], $scene['to'] - $scene['from'], $scene['to']],
            'parts' => $this->partsSense($scene),
            'hundred' => isset($scene['b'])
                ? $this->comparison($scene['a'], $scene['b'], (int) str_pad(substr($scene['a'], 2), 2, '0') <=> (int) str_pad(substr($scene['b'], 2), 2, '0'))
                : [[$scene['a']], $scene['a'], null],
            'grid' => $this->gridSense($scene),
            'division' => $this->divisionSense($scene),
            'round' => $this->roundSense($scene),
            default => match ($scene['sign'] ?? null) {
                '+' => [["{$scene['a']}+{$scene['b']}"], $scene['a'] + $scene['b'], $scene['a']],
                '−' => [["{$scene['a']}−{$scene['b']}"], $scene['a'] - $scene['b'], $scene['a']],
                default => [[], $scene['a'], $scene['a']],
            },
        };
    }

    /**
     * @param  array<string, mixed>  $scene
     * @return array{list<string>, int, int}
     */
    private function barSense(array $scene): array
    {
        if ($scene['model'] === 'parts') {
            $known = array_sum($scene['known']);

            return $scene['ask'] === 'whole'
                ? [[implode('+', $scene['known'])], $known, $scene['known'][0]]
                : [[$scene['whole'].'−'.implode('−', $scene['known'])], $scene['whole'] - $known, $scene['whole']];
        }

        if ($scene['model'] === 'times') {
            ['one' => $one, 'times' => $times] = $scene;

            return $scene['ask'] === 'second'
                ? [["{$one}·{$times}", "{$times}·{$one}"], $one * $times, $one]
                : [["{$one}·{$times}+{$one}", "{$one}+{$one}·{$times}"], $one * ($times + 1), $one];
        }

        $a = $scene['a'];

        return match ($scene['ask']) {
            'second' => [["{$a}+{$scene['by']}"], $a + $scene['by'], $a],
            'both' => [["{$a}+{$a}+{$scene['by']}"], 2 * $a + $scene['by'], $a],
            default => [[max($a, $scene['b']).'−'.min($a, $scene['b'])], abs($a - $scene['b']), max($a, $scene['b'])],
        };
    }

    /**
     * @return array{list<string>, string, null}
     */
    private function comparison(string $first, string $second, int $order): array
    {
        [$sign, $turned] = [['<', '>'], ['=', '='], ['>', '<']][$order + 1];

        return [["{$first}{$sign}{$second}", "{$second}{$turned}{$first}"], "{$first} {$sign} {$second}", null];
    }

    /**
     * @param  array<string, mixed>  $scene
     * @return array{list<string>, string, null}
     */
    private function partsSense(array $scene): array
    {
        [['n' => $n, 'k' => $k]] = $scene['rows'];

        if (isset($scene['of'])) {
            $share = "{$scene['of']}:{$n}".($k > 1 ? "·{$k}" : '');

            return [[$share], $this->spaced($share).' = '.intdiv($scene['of'], $n) * $k, null];
        }

        if ($scene['ask'] === 'compare') {
            ['n' => $m, 'k' => $l] = $scene['rows'][1];

            return $this->comparison("{$k}/{$n}", "{$l}/{$m}", $k * $m <=> $l * $n);
        }

        if ($scene['ask'] === 'shade') {
            $fractions = array_map(fn (array $row): string => "{$row['k']}/{$row['n']}", $scene['rows']);

            return [$fractions, implode(', ', $fractions), null];
        }

        [$sign, $change] = $scene['ask'] === 'add' ? ['+', $scene['rows'][0]['more']] : ['−', $scene['rows'][0]['less']];
        $expression = "{$k}/{$n}{$sign}{$change}/{$n}";
        $top = $sign === '+' ? $k + $change : $k - $change;

        return [$sign === '+' ? [$expression, "{$change}/{$n}+{$k}/{$n}"] : [$expression], $this->spaced($expression)." = {$top}/{$n}", null];
    }

    /**
     * @param  array<string, mixed>  $scene
     * @return array{list<string>, string, null}
     */
    private function gridSense(array $scene): array
    {
        ['w' => $w, 'h' => $h] = $scene;
        $unit = isset($scene['unit']) ? " {$scene['unit']}" : '';

        if ($scene['show'] === 'area') {
            return [["{$w}·{$h}", "{$h}·{$w}"], "{$w} · {$h} = ".$w * $h.($unit === '' ? '' : "{$unit}²"), null];
        }

        $sums = array_merge(...array_map(fn (array $pair): array => [
            "({$pair[0]}+{$pair[1]})·2", "2·({$pair[0]}+{$pair[1]})",
            "{$pair[0]}+{$pair[1]}+{$pair[0]}+{$pair[1]}", "{$pair[0]}+{$pair[0]}+{$pair[1]}+{$pair[1]}", "{$pair[0]}+{$pair[1]}+{$pair[1]}+{$pair[0]}",
            "{$pair[0]}·2+{$pair[1]}·2", "2·{$pair[0]}+2·{$pair[1]}",
        ], [[$w, $h], [$h, $w]]));

        return [$sums, "({$w} + {$h}) · 2 = ".($w + $h) * 2 .$unit, null];
    }

    /**
     * @param  array<string, mixed>  $scene
     * @return array{list<string>, string, null}
     */
    private function divisionSense(array $scene): array
    {
        ['a' => $a, 'b' => $b] = $scene;
        $rest = $a % $b;

        return [["{$a}:{$b}"], "{$a} : {$b} = ".intdiv($a, $b).($rest > 0 ? " (qold. {$rest})" : ''), null];
    }

    /**
     * @param  array<string, mixed>  $scene
     * @return array{list<string>, string, null}
     */
    private function roundSense(array $scene): array
    {
        ['n' => $n, 'to' => $to] = $scene;
        $low = $n - $n % $to;
        $high = $low + $to;

        return [["{$high}−{$n}", "{$n}−{$low}"], "{$n} ≈ ".($n - $low < $high - $n ? $low : $high), null];
    }

    private function spaced(string $expression): string
    {
        return (string) preg_replace('/[+−·:]/u', ' $0 ', $expression);
    }

    /**
     * @param  list<string>  $calculations
     * @param  list<string>  $expressions
     */
    private function agrees(array $calculations, array $expressions, int|string $result, ?int $first): bool
    {
        foreach ($calculations as $calculation) {
            $whole = str_replace(' ', '', $calculation);

            foreach ([...(array) preg_split('/[=<>]/', $whole), $whole] as $side) {
                foreach ($expressions as $expression) {
                    if (preg_match('/(?<![\d,·:−\/])'.preg_quote($expression, '/').'(?![\d,·:\/])/u', (string) $side) === 1) {
                        return true;
                    }
                }

                if ($first !== null && preg_match('/(?<![\d,\/])'.$first.'(?![\d,\/])/u', (string) $side) === 1 && ($expressions === [] || $this->equals((string) $side, $result))) {
                    return true;
                }
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $scene
     * @return array{string, string, string}
     */
    private function weighed(array $scene): array
    {
        $unknown = $this->unknown($scene);
        [$left, $right] = array_map(
            fn (string $side): array => array_map(fn (int|string $value): int => $value === 'x' ? $unknown : (int) $value, $scene[$side]),
            ['left', 'right'],
        );

        return [implode(' + ', $left), ['<', '=', '>'][1 + (array_sum($left) <=> array_sum($right))], implode(' + ', $right)];
    }

    /**
     * @param  array<string, mixed>  $scene
     */
    private function unknown(array $scene): int
    {
        $sum = fn (string $side): int => array_sum(array_filter($scene[$side], 'is_int'));

        return in_array('x', $scene['left'], true) ? $sum('right') - $sum('left') : $sum('left') - $sum('right');
    }

    /**
     * @param  list<string>  $calculations
     * @param  array<string, mixed>  $scene
     */
    private function shows(array $calculations, array $scene): bool
    {
        foreach ($calculations as $calculation) {
            if ($scene['type'] === 'scale' ? $this->showsScale($calculation, $scene) : $this->showsPlaces($calculation, $scene)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $scene
     */
    private function showsScale(string $calculation, array $scene): bool
    {
        $shown = implode('', str_replace(' ', '', $this->weighed($scene)));

        return preg_match('/(?<![\d,+−·:])'.preg_quote($shown, '/').'(?![\d,+−·:])/u', str_replace(' ', '', $calculation)) === 1;
    }

    /**
     * @param  array<string, mixed>  $scene
     */
    private function showsPlaces(string $calculation, array $scene): bool
    {
        ['big' => $big, 'small' => $small] = $scene;
        [$large, $little] = explode(' ', $scene['units']);
        $amount = '/\A'.$big.$large.($small > 0 ? $small.$little : '').'\z/u';
        $whole = '/\A'.($big * 1000 + $small)."(?:{$little})?\z/u";

        foreach ((array) preg_split('/[=<>]/', (string) preg_replace('/\s+/u', '', $calculation)) as $side) {
            if (preg_match($amount, (string) $side) === 1 || preg_match($whole, (string) $side) === 1) {
                return true;
            }
        }

        return false;
    }

    private function equals(string $side, int $result): bool
    {
        try {
            return MathsCalculation::value(MathsCalculation::tree($side)) === [$result, 1];
        } catch (InvalidArgumentException|TypeError) {
            return false;
        }
    }

    /**
     * @param  array<string, mixed>  $scene
     * @param  list<string>  $problems
     * @return list<string>
     */
    private function pairProblems(array $scene, int $most, string $at, array $problems = []): array
    {
        if (isset($scene['b']) !== isset($scene['sign'])) {
            return [...$problems, "{$at}: b and sign must stand together"];
        }

        if (($scene['sign'] ?? '') === '+' && $most < $scene['a'] + $scene['b']) {
            $problems[] = "{$at}: the total must be at most {$most}";
        }

        if (($scene['sign'] ?? '') === '−' && $scene['a'] < $scene['b']) {
            $problems[] = "{$at}: b must be at most a";
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $scene
     * @return list<string>
     */
    private function wayProblems(array $scene, string $at): array
    {
        return isset($scene['way']) && (($scene['sign'] ?? '') !== '−' || $scene['a'] <= 10)
            ? ["{$at}.way: needs a difference from more than 10"] : [];
    }

    /**
     * @param  array<string, mixed>  $scene
     * @return list<string>
     */
    private function lineProblems(array $scene, string $at): array
    {
        ['min' => $min, 'max' => $max, 'tick' => $tick, 'label' => $label, 'from' => $here] = $scene;

        if ($max <= $min || ($max - $min) % $tick !== 0) {
            return ["{$at}.max: must lie a whole number of ticks after min"];
        }

        $problems = [];

        if (($max - $min) / $tick > 100) {
            $problems[] = "{$at}.tick: at most 100 parts can be drawn";
        }

        if ($label % $tick !== 0 || $label > $max - $min) {
            $problems[] = "{$at}.label: must be a whole number of ticks inside the line";
        }

        foreach ([0, ...$scene['jumps']] as $index => $jump) {
            $here += $jump;

            if ($here < $min || $here > $max || ($here - $min) % $tick !== 0) {
                $problems[] = $index === 0 ? "{$at}.from: must be a tick of the line" : "{$at}.jumps.".($index - 1).": lands on {$here}, which is not a tick of the line";
            } elseif ($index > 0 && $jump === 0) {
                $problems[] = "{$at}.jumps.".($index - 1).': must not be 0';
            }
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $scene
     * @return list<string>
     */
    private function barProblems(array $scene, string $at): array
    {
        $needed = self::BARS[$scene['model']][$scene['ask']] ?? null;

        if ($needed === null) {
            return ["{$at}.ask: {$scene['model']} asks ".implode(' or ', array_keys(self::BARS[$scene['model']]))];
        }

        $given = array_values(array_intersect(['known', 'whole', 'a', 'b', 'by', 'one', 'times'], array_keys($scene)));

        if (array_diff($needed, $given) !== [] || array_diff($given, $needed) !== []) {
            return ["{$at}: {$scene['model']} that asks {$scene['ask']} needs exactly ".implode(', ', $needed)];
        }

        if ($scene['ask'] === 'whole' && count($scene['known']) < 2) {
            return ["{$at}.known: a whole needs two or three parts"];
        }

        $problems = [];
        $names = $scene['model'] === 'parts' ? count($scene['known']) + ($scene['ask'] === 'part' ? 1 : 0) : 2;

        if (count($scene['names']) !== $names) {
            $problems[] = "{$at}.names: must hold {$names} names here";
        }

        if (isset($scene['whole']) && array_sum($scene['known']) >= $scene['whole']) {
            $problems[] = "{$at}.whole: must be greater than its known parts";
        }

        if (isset($scene['b']) && $scene['a'] === $scene['b']) {
            $problems[] = "{$at}.b: must differ from a";
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $scene
     * @return list<string>
     */
    private function shareProblems(array $scene, string $at): array
    {
        ['total' => $total, 'plates' => $plates] = $scene;

        if ($total % $plates !== 0) {
            return ["{$at}.total: must be a multiple of plates"];
        }

        return intdiv($total, $plates) < 2 || intdiv($total, $plates) > 9 ? ["{$at}.total: each plate must get 2 to 9"] : [];
    }

    /**
     * @param  array<string, mixed>  $scene
     * @return list<string>
     */
    private function rulerProblems(array $scene, string $at): array
    {
        ['from' => $from, 'to' => $to, 'max' => $max, 'way' => $way] = $scene;
        $problems = $to - $from < 2 || $to - $from > 10 ? ["{$at}.to: must be 2 to 10 more than from"] : [];

        if ($max < $to) {
            $problems[] = "{$at}.max: must not be below to";
        }

        if ($way === 'zero' && $from === 0) {
            $problems[] = "{$at}.from: must be at least 1 when the ruler is pushed";
        }

        return $problems;
    }

    /**
     * @param  array<string, mixed>  $scene
     * @return list<string>
     */
    private function scaleProblems(array $scene, string $kind, string $at): array
    {
        $unknown = count(array_keys([...$scene['left'], ...$scene['right']], 'x', true));
        $problems = [];

        foreach (['left', 'right'] as $side) {
            if (array_sum(array_filter($scene[$side], 'is_int')) > 20) {
                $problems[] = "{$at}.{$side}: at most 20 cubes lie in a pan";
            }
        }

        if ($unknown > 1) {
            return [...$problems, "{$at}: only one x may stand in the two pans"];
        }

        if ($unknown === 0) {
            return $kind === 'build' ? [...$problems, "{$at}: needs an x on a build slide"] : $problems;
        }

        $least = $kind === 'build' ? 2 : 1;
        $value = $this->unknown($scene);

        return $value < $least || $value > 10 ? [...$problems, "{$at}: x must be {$least} to 10, is {$value}"] : $problems;
    }

    /**
     * @param  array<string, mixed>  $scene
     * @return list<string>
     */
    private function clockProblems(array $scene, string $kind, string $at): array
    {
        if (isset($scene['ask']) && ! (isset($scene['to']) && $kind === 'build')) {
            return ["{$at}.ask: needs to, on a build slide"];
        }

        if (! isset($scene['to'])) {
            return in_array($kind, ['think', 'explain', 'steps'], true) ? [] : ["{$at}.to: is missing, only think, explain and steps slides may ask for the time"];
        }

        $minutes = function (string $time): int {
            [$hours, $minutes] = array_map('intval', explode(':', $time));

            return $hours % 12 * 60 + $minutes;
        };
        $passed = ($minutes($scene['to']) - $minutes($scene['from']) + 720) % 720;

        return $passed === 0 || $passed > 180 ? ["{$at}.to: must be within 3 hours after from"] : [];
    }

    /**
     * @param  array<string, mixed>  $scene
     * @return list<string>
     */
    private function partsProblems(array $scene, string $at): array
    {
        ['rows' => $rows, 'ask' => $ask] = $scene;
        $wanted = ['compare' => 2, 'add' => 1, 'take' => 1][$ask] ?? null;
        $problems = $wanted !== null && count($rows) !== $wanted ? ["{$at}.rows: {$ask} needs exactly {$wanted}"] : [];

        if (isset($scene['item']) && ! isset($scene['of'])) {
            $problems[] = "{$at}.item: needs of";
        }

        $change = ['add' => 'more', 'take' => 'less'][$ask] ?? null;

        foreach ($rows as $index => $row) {
            $here = "{$at}.rows.{$index}";

            if ($row['n'] < $row['k'] + ($row['more'] ?? 0)) {
                $problems[] = "{$here}: k and more must be at most n";
            }

            if (($row['less'] ?? 0) > $row['k']) {
                $problems[] = "{$here}.less: must be at most k";
            }

            foreach (['more' => 'add', 'less' => 'take'] as $field => $owner) {
                if (isset($row[$field]) !== ($field === $change)) {
                    $problems[] = "{$here}.{$field}: ".($field === $change ? "is needed to {$owner}" : "is allowed only to {$owner}");
                }
            }
        }

        if ($ask === 'shade' && array_sum(array_column($rows, 'k')) === 0) {
            $problems[] = "{$at}.rows: at least one piece must be shaded";
        }

        if (! isset($scene['of'])) {
            return $problems;
        }

        if ($ask !== 'shade' || count($rows) !== 1) {
            return [...$problems, "{$at}.of: is allowed only to shade one row"];
        }

        if ($scene['of'] % $rows[0]['n'] !== 0 || $scene['of'] > 9 * $rows[0]['n']) {
            $problems[] = "{$at}.of: must give each of the {$rows[0]['n']} pieces 1 to 9 things";
        }

        return $problems;
    }
}
