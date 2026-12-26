<?php

namespace App\Services\Home;

use RuntimeException;

final class HomeCardDeal
{
    public const PUBLIC_SEED = 'public';

    private const GAMES = ['tug_of_war', 'true_false', 'odd_one_out', 'jeopardy', 'baraban'];

    private const PICK_ORDER = ['tug_of_war', 'jeopardy', 'odd_one_out', 'true_false', 'baraban'];

    private const DEMO_GAME = 'tug_of_war';

    private const PLACES_PER_GAME = 2;

    private const GAMES_WITH_ONE_MORE = 2;

    private const FEWEST_OTHERS = 3;

    /**
     * @param  array<string, array<string, list<string>>>  $pools
     * @param  array<string, mixed>  $offered
     * @param  list<string>  $substitutes
     * @return array{cards: list<array{key: string, set: string|null}>, substitutions: list<string>}
     */
    public function deal(array $pools, array $offered, array $substitutes, string $seed): array
    {
        $cards = $this->places($pools, $seed);
        $used = [];

        foreach (self::PICK_ORDER as $game) {
            foreach ($cards as $index => $card) {
                if ($card['game'] !== $game || $card['demo']) {
                    continue;
                }

                $set = $this->best($pools[$game][$card['topic']] ?? [], $used, $seed);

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
            $found = $this->replacement($pools, $offered, $used, $card['game'], $card['topic'], $seed);

            if ($found === null || $found['game'] !== $card['game'] || $found['topic'] !== $card['topic']) {
                $substitutions[] = $card['game'].'_'.$card['topic'];
            }

            if ($found === null) {
                $cards[$index]['set'] = null;
                $cards[$index]['subject'] = array_shift($substitutes);

                continue;
            }

            $used[$found['set']] = true;
            $cards[$index] = [...$card, ...$found];
        }

        usort($cards, fn (array $a, array $b): int => $this->compare($seed, 'place:'.$a['place'], 'place:'.$b['place']));

        if ($seed === self::PUBLIC_SEED) {
            usort($cards, fn (array $a, array $b): int => (int) $b['demo'] <=> (int) $a['demo']);
        }

        return [
            'cards' => array_map(fn (array $card): array => match (true) {
                $card['demo'] => ['key' => 'tug_math', 'set' => null],
                $card['set'] === null => ['key' => 'tug_'.$card['subject'], 'set' => null],
                default => ['key' => $card['game'].'_'.$card['topic'], 'set' => $card['set']],
            }, $cards),
            'substitutions' => $substitutions,
        ];
    }

    /**
     * @param  array<string, array<string, list<string>>>  $pools
     * @return list<array{place: string, game: string, topic: string, demo: bool, set: string|null, subject: string|null}>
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
     * @return array{game: string, topic: string, set: string}|null
     */
    private function replacement(array $pools, array $offered, array $used, string $game, string $topic, string $seed): ?array
    {
        $topics = [$topic, $topic === 'math' ? 'other' : 'math'];
        $others = array_values(array_diff(self::GAMES, [$game]));

        foreach ([$game, ...$this->ranked($others, 'game:', $seed)] as $candidate) {
            foreach ($topics as $candidateTopic) {
                $sets = array_values(array_filter(
                    $pools[$candidate][$candidateTopic] ?? [],
                    fn (string $set): bool => isset($offered[$set]),
                ));
                $set = $this->best($sets, $used, $seed);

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
     */
    private function best(array $sets, array $used, string $seed): ?string
    {
        $free = array_values(array_filter($sets, fn (string $set): bool => ! isset($used[$set])));

        return $this->ranked($free, 'set:', $seed)[0] ?? null;
    }

    /**
     * @param  list<string>  $names
     * @return list<string>
     */
    private function ranked(array $names, string $prefix, string $seed): array
    {
        usort($names, fn (string $a, string $b): int => $this->compare($seed, $prefix.$a, $prefix.$b));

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
