<?php

namespace App\Services\Games\Projection;

use App\Models\ContentItem;
use App\Services\Games\GameContentService;
use Illuminate\Support\Collection;

final readonly class GroupingState
{
    /**
     * @param  list<array{key: string, name: string}>  $groups
     * @param  array<int, array{text: string, picture: int|null, group: string}>  $cards
     */
    private function __construct(
        private string $kind,
        public ?string $day,
        private array $groups,
        private array $cards,
    ) {}

    /**
     * @param  Collection<int, ContentItem>  $items
     */
    public static function stored(Collection $items): self
    {
        $groups = [];
        $cards = [];

        foreach ($items as $item) {
            $payload = is_array($item->answer_payload) ? $item->answer_payload : [];

            if ($item->type === GameContentService::ITEM_GROUPING_GROUP) {
                $groups[] = ['key' => trim((string) ($payload['key'] ?? '')), 'name' => (string) $item->prompt];
            }

            if ($item->type === GameContentService::ITEM_GROUPING_ELEMENT) {
                $cards[(int) $item->getKey()] = [
                    'text' => ($payload['content_type'] ?? 'text') === 'text'
                        ? (string) $item->prompt
                        : (string) ($payload['caption'] ?? ''),
                    'picture' => self::picture($item),
                    'group' => trim((string) ($payload['group_key'] ?? '')),
                ];
            }
        }

        return new self('stored', null, $groups, $cards);
    }

    public static function projected(CanonicalSet $canonical, string $seed, string $day): self
    {
        $layout = Projectors::groupingLayout($canonical, $seed);
        $items = $canonical->set->items->keyBy(fn (ContentItem $item): int => (int) $item->getKey());
        $cards = [];

        foreach ($layout['elements'] as $element) {
            $id = $element['item']->sourceId;
            $cards[$id] = ['text' => $element['text'], 'picture' => self::picture($items->get($id)), 'group' => $element['key']];
        }

        return new self(
            $canonical->groupingMode,
            $canonical->groupingMode === ProjectionPolicy::GROUPING_STATEMENTS ? $day : null,
            $layout['groups'],
            $cards,
        );
    }

    public function revision(): string
    {
        $groups = $this->groups;
        $cards = $this->cards;
        usort($groups, fn (array $a, array $b): int => strcmp($a['key'], $b['key']) ?: strcmp($a['name'], $b['name']));
        ksort($cards);

        return hash_hmac(
            'sha256',
            'grouping-play-revision|'.json_encode([$this->kind, $this->day, $groups, array_keys($cards), array_values($cards)], JSON_THROW_ON_ERROR),
            (string) config('app.key'),
        );
    }

    public function hasRevision(string $revision): bool
    {
        return hash_equals($this->revision(), $revision);
    }

    public function hasCard(int $cardId): bool
    {
        return array_key_exists($cardId, $this->cards);
    }

    public function hasGroup(string $key): bool
    {
        return trim($key) !== '' && in_array(trim($key), array_column($this->groups, 'key'), true);
    }

    public function isRight(int $cardId, string $key): bool
    {
        $right = $this->cards[$cardId]['group'] ?? '';

        return $right !== '' && hash_equals($right, trim($key));
    }

    /**
     * @param  list<int>  $cardIds
     */
    public function isWholeDeck(array $cardIds): bool
    {
        $expected = array_keys($this->cards);
        sort($cardIds);
        sort($expected);

        return $cardIds === $expected;
    }

    /**
     * @param  list<int>  $cardIds
     */
    public function isPartOfDeck(array $cardIds): bool
    {
        return $cardIds !== []
            && count($cardIds) < count($this->cards)
            && count($cardIds) === count(array_unique($cardIds))
            && array_diff($cardIds, array_keys($this->cards)) === [];
    }

    /**
     * @param  array<int, array{element_id: int|string, group_key: string}>  $placements
     * @return array{results: list<array{element_id: int, correct: bool}>, correct_count: int, incorrect_count: int}
     */
    public function grade(array $placements): array
    {
        $results = [];

        foreach ($placements as $placement) {
            $cardId = (int) $placement['element_id'];
            $results[] = ['element_id' => $cardId, 'correct' => $this->isRight($cardId, $placement['group_key'])];
        }

        $correct = count(array_filter(array_column($results, 'correct')));

        return ['results' => $results, 'correct_count' => $correct, 'incorrect_count' => count($results) - $correct];
    }

    private static function picture(?ContentItem $item): ?int
    {
        return $item?->media_id === null ? null : (int) $item->media_id;
    }
}
