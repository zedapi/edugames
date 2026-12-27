<?php

namespace App\Services\Home;

use RuntimeException;

/**
 * @phpstan-type Card array{place: string, game: string, topic: string, demo: bool, set: string|null, subject: string|null}
 */
final class HomeCardDeal
{
    public const PUBLIC_SEED = 'public';

    private const GAMES = ['tug_of_war', 'true_false', 'odd_one_out', 'jeopardy', 'baraban'];

    private const PICK_ORDER = ['tug_of_war', 'jeopardy', 'odd_one_out', 'true_false', 'baraban'];

    private const DEMO_GAME = 'tug_of_war';

    private const PLACES_PER_GAME = 2;

    private const GAMES_WITH_ONE_MORE = 2;

    private const FEWEST_OTHERS = 3;

    private const WIDEST_GAP = 3;

    /**
     * @param  array<string, array<string, list<string>>>  $pools
     * @param  array<string, mixed>  $offered
     * @param  list<string>  $substitutes
     * @param  array<string, int>  $seen
     * @return array{cards: list<array{key: string, set: string|null}>, substitutions: list<string>}
     */
    public function deal(array $pools, array $offered, array $substitutes, string $seed, array $seen = []): array
    {
        $cards = $this->places($pools, $seed);
        $used = [];

        foreach (self::PICK_ORDER as $game) {
            foreach ($cards as $index => $card) {
                if ($card['game'] !== $game || $card['demo']) {
                    continue;
                }

                $set = $this->best($pools[$game][$card['topic']] ?? [], $used, $seen, $seed);

                if ($set === null) {
                    throw new RuntimeException('The home card pools cannot fill '.$card['place'].'.');
                }

                $used[$set] = true;
                $cards[$index]['set'] = $set;
            }
        }

        $substitutions = [];
        $gone = array_filter($cards, fn (array $card): bool => ! $card['demo'] && ! isset($offered[$card['set']]));
        uasort($gone, fn (array $a, array $b): int => $this->compare($seed, 'place:'.$a['place'], 'place:'.$b['place']));

        foreach ($gone as $index => $card) {
            $found = $this->replacement($pools, $offered, $used, $seen, $card['game'], $card['topic'], $seed);

            if ($found === null || $found['game'] !== $card['game'] || $found['topic'] !== $card['topic']) {
                $substitutions[] = $card['game'].'_'.$card['topic'];
            }

            if ($found === null) {
                $cards[$index]['game'] = self::DEMO_GAME;
                $cards[$index]['set'] = null;
                $cards[$index]['subject'] = array_shift($substitutes);

                continue;
            }

            $used[$found['set']] = true;
            $cards[$index] = [...$card, ...$found];
        }

        return [
            'cards' => array_map(fn (array $card): array => match (true) {
                $card['demo'] => ['key' => 'tug_math', 'set' => null],
                $card['set'] === null => ['key' => 'tug_'.$card['subject'], 'set' => null],
                default => ['key' => $card['game'].'_'.$card['topic'], 'set' => $card['set']],
            }, $this->arranged($cards, $seed)),
            'substitutions' => $substitutions,
        ];
    }

    /**
     * @param  array<string, array<string, list<string>>>  $pools
     * @return list<Card>
     */
    private function places(array $pools, string $seed): array
    {
        $more = array_slice($this->ranked(self::GAMES, 'game:', $seed), 0, self::GAMES_WITH_ONE_MORE);
        $cards = [];

        foreach (self::GAMES as $game) {
            $count = self::PLACES_PER_GAME + (int) in_array($game, $more, true);

            for ($number = 1; $number <= $count; $number++) {
                $cards[] = [
                    'place' => $game.':'.$number,
                    'game' => $game,
                    'topic' => 'math',
                    'demo' => $game === self::DEMO_GAME && $number === 1,
                    'set' => null,
                    'subject' => null,
                ];
            }
        }

        $wanted = self::FEWEST_OTHERS + (int) hexdec(substr($this->rank($seed, 'others'), 0, 2)) % 2;
        $candidates = array_filter($cards, fn (array $card): bool => ! $card['demo']);
        uasort($candidates, fn (array $a, array $b): int => $this->compare($seed, 'topic:'.$a['place'], 'topic:'.$b['place']));
        $taken = [];
        $others = 0;

        foreach ($candidates as $index => $card) {
            $game = $card['game'];

            if ($others < $wanted && ($taken[$game] ?? 0) < count($pools[$game]['other'] ?? [])) {
                $cards[$index]['topic'] = 'other';
                $taken[$game] = ($taken[$game] ?? 0) + 1;
                $others++;
            }
        }

        return $cards;
    }

    /**
     * @param  array<string, array<string, list<string>>>  $pools
     * @param  array<string, mixed>  $offered
     * @param  array<string, true>  $used
     * @param  array<string, int>  $seen
     * @return array{game: string, topic: string, set: string}|null
     */
    private function replacement(array $pools, array $offered, array $used, array $seen, string $game, string $topic, string $seed): ?array
    {
        $topics = [$topic, $topic === 'math' ? 'other' : 'math'];
        $others = array_values(array_diff(self::GAMES, [$game]));

        foreach ([$game, ...$this->ranked($others, 'game:', $seed)] as $candidate) {
            foreach ($topics as $candidateTopic) {
                $sets = array_values(array_filter(
                    $pools[$candidate][$candidateTopic] ?? [],
                    fn (string $set): bool => isset($offered[$set]),
                ));
                $set = $this->best($sets, $used, $seen, $seed);

                if ($set !== null) {
                    return ['game' => $candidate, 'topic' => $candidateTopic, 'set' => $set];
                }
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $sets
     * @param  array<string, true>  $used
     * @param  array<string, int>  $seen
     */
    private function best(array $sets, array $used, array $seen, string $seed): ?string
    {
        $free = array_filter($sets, fn (string $set): bool => ! isset($used[$set]));

        if ($free === []) {
            return null;
        }

        $age = fn (string $set): int => $seen[$set] ?? PHP_INT_MIN;
        $longestAgo = min(array_map($age, $free));
        $oldest = array_values(array_filter($free, fn (string $set): bool => $age($set) === $longestAgo));

        return $this->ranked($oldest, 'set:', $seed)[0];
    }

    /**
     * @param  list<Card>  $cards
     * @return list<Card>
     */
    private function arranged(array $cards, string $seed): array
    {
        usort($cards, fn (array $a, array $b): int => $this->compare($seed, 'place:'.$a['place'], 'place:'.$b['place']));
        $first = [];

        if ($seed === self::PUBLIC_SEED) {
            usort($cards, fn (array $a, array $b): int => (int) $b['demo'] <=> (int) $a['demo']);
            $first = [self::DEMO_GAME];
        }

        $hands = [];

        foreach ($cards as $card) {
            $hands[$card['game']][] = $card;
        }

        $left = array_map(count(...), $hands);

        foreach ($first as $game) {
            $left[$game]--;
        }

        $gap = self::WIDEST_GAP;

        while (($games = $this->spaced($first, $left, $gap, $seed)) === null) {
            $gap--;
        }

        return array_map(function (string $game) use (&$hands): array {
            return array_shift($hands[$game]);
        }, $games);
    }

    /**
     * @param  list<string>  $games
     * @param  array<string, int>  $left
     * @return list<string>|null
     */
    private function spaced(array $games, array $left, int $gap, string $seed): ?array
    {
        $places = array_sum($left);

        if ($places === 0) {
            return $games;
        }

        if (max($left) > ceil($places / ($gap + 1))) {
            return null;
        }

        $near = $gap === 0 ? [] : array_slice($games, -$gap);
        $candidates = array_values(array_diff(array_keys(array_filter($left)), $near));

        foreach ($this->ranked($candidates, 'slot:'.count($games).':', $seed) as $game) {
            $found = $this->spaced([...$games, $game], [...$left, $game => $left[$game] - 1], $gap, $seed);

            if ($found !== null) {
                return $found;
            }
        }

        return null;
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private function ranked(array $names, string $prefix, string $seed): array
    {
        $ranks = [];

        foreach ($names as $name) {
            $ranks[$name] = $this->rank($seed, $prefix.$name);
        }

        usort($names, fn (string $a, string $b): int => strcmp($ranks[$a], $ranks[$b]));

        return $names;
    }

    private function compare(string $seed, string $a, string $b): int
    {
        return strcmp($this->rank($seed, $a), $this->rank($seed, $b));
    }

    private function rank(string $seed, string $label): string
    {
        return hash('sha256', $seed.'|'.$label);
    }
}
