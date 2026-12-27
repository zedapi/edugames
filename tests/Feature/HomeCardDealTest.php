<?php

use App\Services\Home\HomeCardDeal;
use App\Services\Home\HomeCardWeek;
use App\Support\HomeCards;
use Carbon\CarbonImmutable;

const HOME_CARD_SUBSTITUTES = ['chemistry', 'geography', 'literature', 'physics', 'russian', 'native', 'turkish', 'english', 'history', 'biology', 'informatics'];

const HOME_CARD_GAMES = ['tug_of_war', 'true_false', 'odd_one_out', 'jeopardy', 'baraban'];

const HOME_CARD_BROWSERS = 60;

/**
 * @return array<string, array<string, list<string>>>
 */
function homeCardConfiguredPools(string $language): array
{
    return array_map(
        fn (array $topics): array => array_map(fn (array $languages): array => $languages[$language] ?? [], $topics),
        (array) config('home.cards.pools'),
    );
}

/**
 * @param  array<string, array{0: int, 1: int}>  $sizes
 * @return array<string, array<string, list<string>>>
 */
function homeCardWrittenPools(array $sizes): array
{
    $pools = [];

    foreach ($sizes as $game => $topics) {
        foreach (array_combine(['math', 'other'], $topics) as $topic => $size) {
            $pools[$game][$topic] = array_map(fn (int $number): string => "{$game}-{$topic}-{$number}", array_slice(range(0, $size), 1));
        }
    }

    return $pools;
}

/**
 * @return array<string, array<string, list<string>>>
 */
function homeCardSmallPools(): array
{
    return homeCardWrittenPools(array_fill_keys(HOME_CARD_GAMES, [6, 6]));
}

/**
 * @return array<string, array<string, list<string>>>
 */
function homeCardUzbekLikePools(): array
{
    $pools = homeCardWrittenPools(['tug_of_war' => [5, 0], 'true_false' => [8, 9], 'odd_one_out' => [6, 9], 'jeopardy' => [3, 0]]);
    $shared = [...$pools['tug_of_war']['math'], ...array_slice($pools['true_false']['math'], 0, 3)];

    return [...$pools, 'baraban' => ['math' => $shared, 'other' => $pools['true_false']['other']]];
}

/**
 * @return array<string, array<string, list<string>>>
 */
function homeCardRussianLikePools(): array
{
    $pools = homeCardWrittenPools(['tug_of_war' => [5, 17], 'true_false' => [5, 4], 'odd_one_out' => [5, 0], 'jeopardy' => [4, 3]]);

    return [...$pools, 'baraban' => $pools['tug_of_war']];
}

/**
 * @param  array{cards: list<array{key: string, set: string|null}>, substitutions: list<string>}  $dealt
 * @param  array<string, array<string, list<string>>>  $pools
 * @param  list<string>  $seen
 * @return list<string>
 */
function homeCardNeedlessRepeats(array $dealt, array $pools, array $seen): array
{
    $needless = [];

    foreach ($dealt['cards'] as $card) {
        if ($card['set'] === null || ! in_array($card['set'], $seen, true)) {
            continue;
        }

        $pool = $pools[HomeCards::gameFor($card['key'])][str_ends_with($card['key'], '_other') ? 'other' : 'math'];
        $unseen = array_diff($pool, $seen, homeCardSets($dealt));

        if ($unseen !== []) {
            $needless[] = $card['key'].' '.$card['set'].' instead of '.implode(' or ', $unseen);
        }
    }

    return $needless;
}

/**
 * @param  array<string, array<string, list<string>>>  $pools
 * @param  list<string>  $gone
 * @return array<string, true>
 */
function homeCardOffered(array $pools, array $gone = []): array
{
    $identifiers = array_merge(...array_values(array_map(fn (array $topics): array => array_merge(...array_values($topics)), $pools)));

    return array_fill_keys(array_values(array_diff($identifiers, $gone)), true);
}

/**
 * @param  array{cards: list<array{key: string, set: string|null}>, substitutions: list<string>}  $dealt
 * @return list<string>
 */
function homeCardGames(array $dealt): array
{
    return array_map(fn (array $card): string => (string) HomeCards::gameFor($card['key']), $dealt['cards']);
}

/**
 * @param  array{cards: list<array{key: string, set: string|null}>, substitutions: list<string>}  $dealt
 * @return list<string>
 */
function homeCardSets(array $dealt): array
{
    return array_values(array_filter(array_column($dealt['cards'], 'set')));
}

/**
 * @param  list<string>  $games
 */
function homeCardNearestTwin(array $games): int
{
    foreach ([1, 2, 3] as $distance) {
        for ($place = $distance; $place < count($games); $place++) {
            if ($games[$place] === $games[$place - $distance]) {
                return $distance;
            }
        }
    }

    return 4;
}

/**
 * @param  array{cards: list<array{key: string, set: string|null}>, substitutions: list<string>}  $dealt
 */
function homeCardPageIsWhole(array $dealt): bool
{
    $keys = array_column($dealt['cards'], 'key');
    $sets = homeCardSets($dealt);
    $perGame = array_count_values(homeCardGames($dealt));
    $others = count(array_filter($keys, fn (string $key): bool => str_ends_with($key, '_other')));

    return count($keys) === 12 && count($perGame) === 5 && min($perGame) === 2 && max($perGame) === 3
        && count(array_keys($keys, 'tug_math', true)) === 1 && in_array($others, [3, 4], true)
        && count($sets) === 11 && count(array_unique($sets)) === 11 && $dealt['substitutions'] === [];
}

function homeCardWeek(): HomeCardWeek
{
    return new HomeCardWeek(new HomeCardDeal);
}

it('keeps the same game apart and repeats no set needlessly over two weeks', function (string $language): void {
    $pools = homeCardConfiguredPools($language);
    $offered = homeCardOffered($pools);
    $monday = CarbonImmutable::parse('2026-12-28');
    $crowded = [];
    $broken = [];
    $needless = [];

    for ($browser = 0; $browser < HOME_CARD_BROWSERS; $browser++) {
        $yesterday = [];
        $shown = [];

        for ($day = 0; $day < 14; $day++) {
            $date = $monday->addDays($day)->format('Ymd');
            $dealt = homeCardWeek()->deal($pools, $offered, HOME_CARD_SUBSTITUTES, 'browser-'.$browser, $date);
            $games = homeCardGames($dealt);

            if (homeCardNearestTwin($games) < 4) {
                $crowded[] = "browser-{$browser} {$date}: ".implode(' ', $games);
            }

            if (! homeCardPageIsWhole($dealt)) {
                $broken[] = "browser-{$browser} {$date}";
            }

            if ($day % 7 === 0) {
                $shown = [];
            }

            $repeats = $day % 7 === 6 ? [] : homeCardNeedlessRepeats($dealt, $pools, $shown);

            if ($day === 7) {
                $repeats = homeCardNeedlessRepeats($yesterday, $pools, homeCardSets($dealt));
            }

            foreach ($repeats as $repeat) {
                $needless[] = "browser-{$browser} {$date}: {$repeat}";
            }

            $shown = [...$shown, ...homeCardSets($dealt)];
            $yesterday = $dealt;
        }
    }

    expect(array_slice($crowded, 0, 3))->toBe([])
        ->and(array_slice($broken, 0, 3))->toBe([])
        ->and(array_slice($needless, 0, 3))->toBe([]);
})->with(['uz', 'en', 'ru', 'de', 'es']);

it('brings few sets back the next day, from Sunday to Monday too', function (Closure $written, float $most): void {
    $pools = $written();
    $offered = homeCardOffered($pools);
    $monday = CarbonImmutable::parse('2026-12-28');
    $repeated = array_fill(1, 13, 0);

    for ($browser = 0; $browser < HOME_CARD_BROWSERS; $browser++) {
        $sets = array_map(
            fn (int $day): array => homeCardSets(homeCardWeek()->deal($pools, $offered, HOME_CARD_SUBSTITUTES, 'browser-'.$browser, $monday->addDays($day)->format('Ymd'))),
            range(0, 13),
        );

        foreach (array_keys($repeated) as $day) {
            $repeated[$day] += count(array_intersect($sets[$day - 1], $sets[$day]));
        }
    }

    expect(array_sum($repeated) / (13 * HOME_CARD_BROWSERS))->toBeLessThanOrEqual($most, 'sets back the next day')
        ->and($repeated[7] / HOME_CARD_BROWSERS)->toBeLessThanOrEqual($most, 'Sunday sets back on Monday');
})->with([
    'pools of the Uzbek sizes' => [fn (): array => homeCardUzbekLikePools(), 2.2],
    'pools of the Russian sizes' => [fn (): array => homeCardRussianLikePools(), 1.0],
]);

it('gives a browser one page a day and another browser another page', function (): void {
    $pools = homeCardConfiguredPools('uz');
    $offered = homeCardOffered($pools);
    $deal = fn (string $browser, string $day): array => homeCardWeek()->deal($pools, $offered, HOME_CARD_SUBSTITUTES, $browser, $day);

    foreach (['20261228', '20261231', '20270103'] as $day) {
        expect($deal('browser-1', $day))->toBe($deal('browser-1', $day))
            ->not->toBe($deal('browser-2', $day));
    }
});

it('starts a week without a memory and then remembers the sets really dealt', function (): void {
    $pools = homeCardSmallPools();
    $seed = fn (string $day): string => hash('sha256', 'home-cards|deal|browser-1|'.$day);
    $whole = (new HomeCardDeal)->deal($pools, homeCardOffered($pools), HOME_CARD_SUBSTITUTES, $seed('20261228'));
    $gone = homeCardSets($whole)[0];
    $offered = homeCardOffered($pools, [$gone]);
    $monday = (new HomeCardDeal)->deal($pools, $offered, HOME_CARD_SUBSTITUTES, $seed('20261228'));
    $seen = array_fill_keys(homeCardSets($monday), 1);
    $tuesday = (new HomeCardDeal)->deal($pools, $offered, HOME_CARD_SUBSTITUTES, $seed('20261229'), $seen);
    $seen = [...$seen, ...array_fill_keys(homeCardSets($tuesday), 2)];
    $wednesday = (new HomeCardDeal)->deal($pools, $offered, HOME_CARD_SUBSTITUTES, $seed('20261230'), $seen);

    expect(array_diff(homeCardSets($monday), homeCardSets($whole)))->toHaveCount(1)
        ->and(homeCardWeek()->deal($pools, $offered, HOME_CARD_SUBSTITUTES, 'browser-1', '20261228'))->toBe($monday)
        ->and(homeCardWeek()->deal($pools, $offered, HOME_CARD_SUBSTITUTES, 'browser-1', '20261229'))->toBe($tuesday)
        ->and(homeCardWeek()->deal($pools, $offered, HOME_CARD_SUBSTITUTES, 'browser-1', '20261230'))->toBe($wednesday);
});

it('takes the sets never shown first and then those shown longest ago', function (): void {
    $pools = homeCardSmallPools();
    $seen = [
        'true_false-math-1' => 3, 'true_false-math-2' => 1, 'true_false-math-4' => 5, 'true_false-math-5' => 4, 'true_false-math-6' => 2,
    ];
    $order = ['true_false-math-3', 'true_false-math-2', 'true_false-math-6', 'true_false-math-1'];
    $counts = [];

    for ($browser = 0; $browser < 60; $browser++) {
        $dealt = (new HomeCardDeal)->deal($pools, homeCardOffered($pools), HOME_CARD_SUBSTITUTES, 'browser-'.$browser, $seen);
        $taken = array_values(array_filter(homeCardSets($dealt), fn (string $set): bool => str_starts_with($set, 'true_false-math-')));
        $counts[count($taken)] = true;

        expect($taken)->toEqualCanonicalizing(array_slice($order, 0, count($taken)));

        $offered = homeCardOffered($pools, array_slice($order, 0, 1));
        $replaced = (new HomeCardDeal)->deal($pools, $offered, HOME_CARD_SUBSTITUTES, 'browser-'.$browser, $seen);

        expect(array_values(array_filter(homeCardSets($replaced), fn (string $set): bool => str_starts_with($set, 'true_false-math-'))))
            ->toEqualCanonicalizing(array_slice($order, 1, count($taken)));
    }

    expect(array_keys($counts))->toContain(2, 3);
});

it('gives robots one spaced list with the demo first in every language', function (string $language): void {
    $pools = homeCardConfiguredPools($language);
    $deal = fn (): array => (new HomeCardDeal)->deal($pools, homeCardOffered($pools), HOME_CARD_SUBSTITUTES, HomeCardDeal::PUBLIC_SEED);
    $dealt = $deal();

    expect($deal())->toBe($dealt)
        ->and($dealt['cards'][0])->toBe(['key' => 'tug_math', 'set' => null])
        ->and(homeCardPageIsWhole($dealt))->toBeTrue()
        ->and(homeCardNearestTwin(homeCardGames($dealt)))->toBe(4);
})->with(['uz', 'en', 'ru', 'de', 'es']);

it('spaces the games as far as the offered sets allow', function (?string $language, Closure $gone, ?array $distances): void {
    $pools = $language === null ? homeCardSmallPools() : homeCardConfiguredPools($language);
    $offered = homeCardOffered($pools, $gone($pools));
    $met = [];
    $pages = [(new HomeCardDeal)->deal($pools, $offered, HOME_CARD_SUBSTITUTES, HomeCardDeal::PUBLIC_SEED)];

    for ($browser = 0; $browser < HOME_CARD_BROWSERS; $browser++) {
        $pages[] = homeCardWeek()->deal($pools, $offered, HOME_CARD_SUBSTITUTES, 'browser-'.$browser, '20270103');
    }

    foreach ($pages as $dealt) {
        $games = homeCardGames($dealt);
        $sets = homeCardSets($dealt);
        $possible = min(4, intdiv(12, max(array_count_values($games))));
        $met[$possible] = true;

        expect($games)->toHaveCount(12)
            ->and(array_unique($sets))->toHaveCount(count($sets))
            ->and(array_diff($sets, array_keys($offered)))->toBe([])
            ->and(homeCardNearestTwin($games))->toBe($possible, implode(' ', $games));
    }

    expect($pages[0]['cards'][0]['key'])->toBe('tug_math');

    if ($distances !== null) {
        expect(array_keys($met))->toEqualCanonicalizing($distances);
    }
})->with([
    'two jeopardy boards left' => [null, fn (array $pools): array => [...array_slice($pools['jeopardy']['math'], 2), ...$pools['jeopardy']['other']], [4, 3]],
    'no jeopardy board' => [null, fn (array $pools): array => [...$pools['jeopardy']['math'], ...$pools['jeopardy']['other']], [2]],
    'nothing offered' => [null, fn (array $pools): array => array_keys(homeCardOffered($pools)), [1]],
    'two jeopardy boards left, uz' => ['uz', fn (array $pools): array => [...array_slice($pools['jeopardy']['math'], 2), ...$pools['jeopardy']['other']], null],
    'no jeopardy board, uz' => ['uz', fn (array $pools): array => [...$pools['jeopardy']['math'], ...$pools['jeopardy']['other']], null],
    'no jeopardy board, ru' => ['ru', fn (array $pools): array => [...$pools['jeopardy']['math'], ...$pools['jeopardy']['other']], null],
    'nothing offered, uz' => ['uz', fn (array $pools): array => array_keys(homeCardOffered($pools)), [1]],
]);

it('deals robots these cards in this order', function (?array $only, array $cards, array $substitutions): void {
    $pools = homeCardSmallPools();
    $offered = $only === null ? homeCardOffered($pools) : array_fill_keys($only, true);
    $dealt = (new HomeCardDeal)->deal($pools, $offered, HOME_CARD_SUBSTITUTES, HomeCardDeal::PUBLIC_SEED);

    expect(array_map(fn (array $card): array => [$card['key'], $card['set']], $dealt['cards']))->toBe($cards)
        ->and($dealt['substitutions'])->toBe($substitutions);
})->with([
    'every set offered' => [null, [
        ['tug_math', null],
        ['odd_one_out_math', 'odd_one_out-math-1'],
        ['true_false_math', 'true_false-math-6'],
        ['baraban_math', 'baraban-math-6'],
        ['jeopardy_math', 'jeopardy-math-2'],
        ['tug_of_war_other', 'tug_of_war-other-6'],
        ['true_false_other', 'true_false-other-2'],
        ['odd_one_out_other', 'odd_one_out-other-1'],
        ['baraban_math', 'baraban-math-3'],
        ['jeopardy_math', 'jeopardy-math-4'],
        ['tug_of_war_other', 'tug_of_war-other-3'],
        ['odd_one_out_math', 'odd_one_out-math-4'],
    ], []],
    'nine sets offered, no jeopardy board' => [[
        'tug_of_war-math-1', 'tug_of_war-math-2', 'tug_of_war-other-1', 'true_false-math-1', 'true_false-math-2',
        'true_false-math-3', 'odd_one_out-math-1', 'baraban-math-1', 'baraban-other-1',
    ], [
        ['tug_math', null],
        ['odd_one_out_math', 'odd_one_out-math-1'],
        ['true_false_math', 'true_false-math-1'],
        ['tug_of_war_other', 'tug_of_war-other-1'],
        ['baraban_math', 'baraban-math-1'],
        ['tug_of_war_math', 'tug_of_war-math-2'],
        ['baraban_other', 'baraban-other-1'],
        ['tug_of_war_math', 'tug_of_war-math-1'],
        ['true_false_math', 'true_false-math-2'],
        ['tug_chemistry', null],
        ['true_false_math', 'true_false-math-3'],
        ['tug_geography', null],
    ], ['baraban_math', 'jeopardy_math', 'jeopardy_math', 'true_false_other', 'odd_one_out_other', 'tug_of_war_other', 'odd_one_out_math']],
]);

it('fills the places of a missing game from the game the seed ranks first', function (string $seed, string $expected): void {
    $pools = homeCardSmallPools();
    $offered = homeCardOffered($pools, [...$pools['jeopardy']['math'], ...$pools['jeopardy']['other']]);
    $whole = array_count_values(homeCardGames((new HomeCardDeal)->deal($pools, homeCardOffered($pools), HOME_CARD_SUBSTITUTES, $seed)));
    $games = array_count_values(homeCardGames((new HomeCardDeal)->deal($pools, $offered, HOME_CARD_SUBSTITUTES, $seed)));

    expect($games[$expected])->toBe($whole[$expected] + $whole['jeopardy']);
})->with([
    ['browser-1', 'baraban'],
    ['browser-2', 'odd_one_out'],
    ['browser-3', 'true_false'],
    ['browser-8', 'tug_of_war'],
]);

it('spaces a subject demo as a tug of war', function (): void {
    $pools = homeCardSmallPools();
    $offered = [];

    foreach (array_diff(HOME_CARD_GAMES, ['tug_of_war']) as $game) {
        $offered += array_fill_keys(array_slice($pools[$game]['math'], 0, 2), true);
    }

    for ($browser = 0; $browser < HOME_CARD_BROWSERS; $browser++) {
        $games = homeCardGames((new HomeCardDeal)->deal($pools, $offered, HOME_CARD_SUBSTITUTES, 'browser-'.$browser));

        expect(array_count_values($games))->toEqual(['tug_of_war' => 4, 'true_false' => 2, 'odd_one_out' => 2, 'jeopardy' => 2, 'baraban' => 2])
            ->and(homeCardNearestTwin($games))->toBe(3, implode(' ', $games));
    }
});

it('replaces a missing set by one of the same game and topic', function (): void {
    $pools = homeCardSmallPools();
    $whole = (new HomeCardDeal)->deal($pools, homeCardOffered($pools), HOME_CARD_SUBSTITUTES, 'browser-1');

    foreach ($whole['cards'] as $card) {
        if ($card['set'] === null) {
            continue;
        }

        $dealt = (new HomeCardDeal)->deal($pools, homeCardOffered($pools, [$card['set']]), HOME_CARD_SUBSTITUTES, 'browser-1');
        $new = array_values(array_diff(homeCardSets($dealt), homeCardSets($whole)));

        expect($dealt['substitutions'])->toBe([])
            ->and(array_column($dealt['cards'], 'key'))->toBe(array_column($whole['cards'], 'key'))
            ->and($new)->toHaveCount(1)
            ->and($new[0])->toStartWith(str_replace(['_math', '_other'], ['-math-', '-other-'], $card['key']))
            ->and(homeCardSets($dealt))->not->toContain($card['set']);
    }
});

it('replaces missing sets by the other topic, then by another game, then by demos', function (): void {
    $pools = homeCardSmallPools();
    $seed = 'browser-1';
    $deal = fn (array $gone): array => (new HomeCardDeal)->deal($pools, homeCardOffered($pools, $gone), HOME_CARD_SUBSTITUTES, $seed);
    $whole = $deal([]);
    $keys = array_count_values(array_column($whole['cards'], 'key'));
    $perGame = array_count_values(homeCardGames($whole));
    $math = $keys['true_false_math'];

    $otherTopic = $deal($pools['true_false']['math']);

    expect($otherTopic['substitutions'])->toBe(array_fill(0, $math, 'true_false_math'))
        ->and(array_count_values(homeCardGames($otherTopic)))->toEqual($perGame)
        ->and(array_count_values(array_column($otherTopic['cards'], 'key'))['true_false_other'])->toBe($perGame['true_false']);

    $otherGame = $deal([...$pools['true_false']['math'], ...$pools['true_false']['other']]);
    $counts = array_count_values(homeCardGames($otherGame));
    $gained = array_filter(array_map(fn (string $game): int => ($counts[$game] ?? 0) - $perGame[$game], array_keys(array_diff_key($perGame, ['true_false' => 0]))));

    expect($otherGame['substitutions'])->toHaveCount($perGame['true_false'])
        ->and($counts)->not->toHaveKey('true_false')
        ->and(array_values($gained))->toBe([$perGame['true_false']])
        ->and(count(preg_grep('/_other\z/', array_column($otherGame['cards'], 'key'))))->toBe(count(preg_grep('/_other\z/', array_column($whole['cards'], 'key'))));

    $demos = $deal(array_keys(homeCardOffered($pools)));

    expect($demos['substitutions'])->toHaveCount(11)
        ->and(homeCardSets($demos))->toBe([])
        ->and(array_column($demos['cards'], 'key'))
        ->toEqualCanonicalizing(['tug_math', ...array_map(fn (string $subject): string => 'tug_'.$subject, HOME_CARD_SUBSTITUTES)]);
});

it('gives each of the five games a fifth of the places of the configured pools', function (): void {
    $perGame = [];
    $pages = 0;

    foreach (['uz', 'en', 'ru', 'de', 'es'] as $language) {
        $pools = homeCardConfiguredPools($language);
        $identifiers = array_merge(...array_values(array_map(fn (array $topics): array => array_merge(...array_values($topics)), $pools)));
        $offered = array_fill_keys($identifiers, true);

        for ($browser = 0; $browser < 400; $browser++) {
            $dealt = (new HomeCardDeal)->deal($pools, $offered, HOME_CARD_SUBSTITUTES, 'browser-'.$browser.'|'.$language);
            $keys = array_column($dealt['cards'], 'key');
            $sets = array_values(array_filter(array_column($dealt['cards'], 'set')));
            $games = array_count_values(array_map(fn (string $key): string => (string) HomeCards::gameFor($key), $keys));
            $others = count(array_filter($keys, fn (string $key): bool => str_ends_with($key, '_other')));

            if (count($keys) !== 12 || count($games) !== 5 || min($games) !== 2 || max($games) !== 3
                || count(array_keys($keys, 'tug_math', true)) !== 1 || ! in_array($others, [3, 4], true)
                || count($sets) !== 11 || count(array_unique($sets)) !== 11 || $dealt['substitutions'] !== []) {
                $this->fail($language.' browser-'.$browser.' has a broken page');
            }

            foreach ($games as $game => $count) {
                $perGame[$game] = ($perGame[$game] ?? 0) + $count;
            }

            $pages++;
        }
    }

    expect($pages)->toBe(2000);

    foreach ($perGame as $game => $count) {
        expect($count / ($pages * 12))->toBeBetween(0.19, 0.21, $game);
    }
});

it('refuses pools that cannot fill the first pass and names the place', function (): void {
    expect(fn () => (new HomeCardDeal)->deal([], [], HOME_CARD_SUBSTITUTES, HomeCardDeal::PUBLIC_SEED))
        ->toThrow(RuntimeException::class, 'The home card pools cannot fill tug_of_war:2.');
});
