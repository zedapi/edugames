<?php

use App\Services\Home\HomeCardDeal;
use App\Support\HomeCards;

const HOME_CARD_SUBSTITUTES = ['chemistry', 'geography', 'literature', 'physics', 'russian', 'native', 'turkish', 'english', 'history', 'biology', 'informatics'];

/**
 * @return array{pools: array<string, mixed>, cases: list<array<string, mixed>>}
 */
function homeCardDealFixture(): array
{
    return json_decode((string) file_get_contents(__DIR__.'/../Fixtures/home-card-deal.json'), true, 32, JSON_THROW_ON_ERROR);
}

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

it('deals the cards of the reference cases', function (int $number): void {
    $fixture = homeCardDealFixture();
    $case = $fixture['cases'][$number];
    $pools = $fixture['pools'][$case['language']];
    $identifiers = array_merge(...array_values(array_map(fn (array $topics): array => array_merge(...array_values($topics)), $pools)));
    $offered = array_fill_keys(array_values(array_diff($identifiers, $case['gone'])), true);

    $dealt = (new HomeCardDeal)->deal($pools, $offered, HOME_CARD_SUBSTITUTES, $case['seed']);

    expect(array_map(fn (array $card): array => [$card['key'], $card['set']], $dealt['cards']))->toBe($case['cards'])
        ->and($dealt['substitutions'])->toBe($case['substitutions']);
})->with(fn (): array => array_combine(
    array_column(homeCardDealFixture()['cases'], 'name'),
    array_map(fn (int $number): array => [$number], array_keys(homeCardDealFixture()['cases'])),
));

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
