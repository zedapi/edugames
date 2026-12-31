<?php

namespace App\Services\Games\Projection;

use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Services\Games\GameContentService;
use Illuminate\Support\Collection;

/**
 * Reads a set's stored items — whatever game they were authored for — into the
 * shared canonical shape the projectors consume.
 */
final class CanonicalSetReader
{
    public function __construct(private readonly GameContentService $games) {}

    public function read(ContentSet $set, ?string $locale = null): CanonicalSet
    {
        $set->loadMissing([
            'items.options' => fn ($query) => $query->orderBy('sort_order'),
            'items.options.media',
            'items.media',
        ]);

        $gameKey = $this->games->normalizeGameKey((string) data_get($set->config, 'game_key'));
        $items = $set->items->sortBy('sort_order')->values();

        return match ($gameKey) {
            GameContentService::GAME_GROUPING => $this->readGrouping($set, $gameKey, $items, $locale),
            GameContentService::GAME_MATCH_PAIRS => $this->readMatchPairs($set, $gameKey, $items, $locale),
            GameContentService::GAME_JEOPARDY => $this->readJeopardy($set, $gameKey, $items, $locale),
            GameContentService::GAME_TICKETS => $this->readTickets($set, $gameKey, $items, $locale),
            default => $this->readChoiceQuiz($set, $gameKey, $items, $locale),
        };
    }

    /**
     * @param  Collection<int, ContentItem>  $items
     */
    private function readChoiceQuiz(ContentSet $set, string $gameKey, Collection $items, ?string $locale): CanonicalSet
    {
        $canonical = [];

        foreach ($items as $item) {
            $payload = is_array($item->answer_payload) ? $item->answer_payload : [];
            $kind = $payload['kind'] ?? null;

            if ($kind === 'boolean') {
                $answer = (bool) ($payload['correct'] ?? false);
                $canonical[] = new CanonicalItem(
                    sourceId: (int) $item->getKey(),
                    promptType: 'text',
                    promptText: trim((string) $item->prompt),
                    promptImageUrl: $this->imageUrl($item, $set, $locale),
                    promptImageKey: $item->media?->uuid,
                    answerText: $answer ? __('games.builder.true') : __('games.builder.false'),
                    booleanAnswer: $answer,
                );

                continue;
            }

            $correct = $item->options->first(fn (ContentItemOption $o): bool => (bool) $o->is_correct);

            if (! $correct) {
                continue;
            }

            $canonical[] = new CanonicalItem(
                sourceId: (int) $item->getKey(),
                promptType: 'text',
                promptText: trim((string) $item->prompt),
                promptImageUrl: $this->imageUrl($item, $set, $locale),
                promptImageKey: $item->media?->uuid,
                answerText: trim((string) $correct->text),
                authoredDistractors: $this->authoredDistractors($item),
            );
        }

        return new CanonicalSet($set, $gameKey, $this->renderable($canonical));
    }

    /**
     * @return list<string>
     */
    private function authoredDistractors(ContentItem $item): array
    {
        $texts = [];

        foreach ($item->options as $option) {
            if ((bool) $option->is_correct) {
                continue;
            }

            $text = trim((string) $option->text);

            if ($text !== '') {
                $texts[] = $text;
            }
        }

        return $texts;
    }

    /**
     * @param  Collection<int, ContentItem>  $items
     */
    private function readMatchPairs(ContentSet $set, string $gameKey, Collection $items, ?string $locale): CanonicalSet
    {
        $canonical = [];

        foreach ($items as $item) {
            if ($item->type !== GameContentService::ITEM_MATCH_PAIR) {
                continue;
            }

            $payload = is_array($item->answer_payload) ? $item->answer_payload : [];
            $leftType = (data_get($payload, 'left.type') === 'image') ? 'image' : 'text';
            $rightType = (data_get($payload, 'right.type') === 'image') ? 'image' : 'text';
            $right = $item->options->first();

            if (! $right) {
                continue;
            }

            $canonical[] = new CanonicalItem(
                sourceId: (int) $item->getKey(),
                promptType: $leftType,
                promptText: trim((string) $item->prompt),
                promptImageUrl: $this->imageUrl($item, $set, $locale),
                promptImageKey: $item->media?->uuid,
                answerType: $rightType,
                answerText: trim((string) $right->text),
                answerImageUrl: $this->optionImageUrl($right, $set, $locale),
            );
        }

        return new CanonicalSet($set, $gameKey, $this->renderable($canonical));
    }

    /**
     * @param  Collection<int, ContentItem>  $items
     */
    private function readGrouping(ContentSet $set, string $gameKey, Collection $items, ?string $locale): CanonicalSet
    {
        $groupNames = [];

        foreach ($items as $item) {
            if ($item->type !== GameContentService::ITEM_GROUPING_GROUP) {
                continue;
            }

            $key = trim((string) data_get($item->answer_payload, 'key', ''));
            $name = trim((string) $item->prompt);

            if ($key !== '' && $name !== '') {
                $groupNames[$key] = $name;
            }
        }

        $canonical = [];

        foreach ($items as $item) {
            if ($item->type !== GameContentService::ITEM_GROUPING_ELEMENT) {
                continue;
            }

            $payload = is_array($item->answer_payload) ? $item->answer_payload : [];
            $groupKey = trim((string) ($payload['group_key'] ?? ''));
            $groupName = $groupNames[$groupKey] ?? null;

            if ($groupName === null) {
                continue;
            }

            $isImage = ($payload['content_type'] ?? 'text') === 'image';

            $canonical[] = new CanonicalItem(
                sourceId: (int) $item->getKey(),
                promptType: $isImage ? 'image' : 'text',
                promptText: $isImage
                    ? trim((string) ($payload['caption'] ?? ''))
                    : trim((string) $item->prompt),
                promptImageUrl: $this->imageUrl($item, $set, $locale),
                promptImageKey: $item->media?->uuid,
                answerText: $groupName,
                bucket: $groupName,
            );
        }

        return new CanonicalSet($set, $gameKey, $this->renderable($canonical), array_values($groupNames));
    }

    /**
     * @param  Collection<int, ContentItem>  $items
     */
    private function readJeopardy(ContentSet $set, string $gameKey, Collection $items, ?string $locale): CanonicalSet
    {
        $canonical = [];
        $buckets = [];

        foreach ($items as $item) {
            if ($item->type !== GameContentService::ITEM_JEOPARDY) {
                continue;
            }

            $payload = is_array($item->answer_payload) ? $item->answer_payload : [];
            $category = trim((string) ($payload['category'] ?? ''));
            $isImage = ($payload['content_type'] ?? 'text') === 'image';

            if ($category !== '' && ! in_array($category, $buckets, true)) {
                $buckets[] = $category;
            }

            $canonical[] = new CanonicalItem(
                sourceId: (int) $item->getKey(),
                promptType: $isImage ? 'image' : 'text',
                promptText: $isImage
                    ? trim((string) ($payload['caption'] ?? ''))
                    : trim((string) $item->prompt),
                promptImageUrl: $this->imageUrl($item, $set, $locale),
                promptImageKey: $item->media?->uuid,
                answerText: trim((string) ($payload['answer'] ?? '')),
                bucket: $category !== '' ? $category : null,
            );
        }

        return new CanonicalSet($set, $gameKey, $this->renderable($canonical), $buckets);
    }

    /**
     * @param  Collection<int, ContentItem>  $items
     */
    private function readTickets(ContentSet $set, string $gameKey, Collection $items, ?string $locale): CanonicalSet
    {
        $canonical = [];
        $buckets = [];

        foreach ($items as $item) {
            if ($item->type !== GameContentService::ITEM_TICKETS) {
                continue;
            }

            $payload = is_array($item->answer_payload) ? $item->answer_payload : [];
            $bucket = __('tickets.show_ticket', ['number' => max(1, (int) ($payload['ticket'] ?? 1))]);

            if (! in_array($bucket, $buckets, true)) {
                $buckets[] = $bucket;
            }

            $canonical[] = new CanonicalItem(
                sourceId: (int) $item->getKey(),
                promptType: 'text',
                promptText: trim((string) $item->prompt),
                promptImageUrl: $this->imageUrl($item, $set, $locale),
                promptImageKey: $item->media?->uuid,
                answerText: trim((string) ($payload['answer'] ?? '')),
                bucket: $bucket,
            );
        }

        return new CanonicalSet($set, $gameKey, $this->renderable($canonical), $buckets);
    }

    /**
     * @param  list<CanonicalItem>  $items
     * @return list<CanonicalItem>
     */
    private function renderable(array $items): array
    {
        return array_values(array_filter(
            $items,
            fn (CanonicalItem $item): bool => $item->hasRenderablePrompt() && $item->hasRenderableAnswer(),
        ));
    }

    private function imageUrl(ContentItem $item, ContentSet $set, ?string $locale): ?string
    {
        $url = $this->games->questionImageUrl($item->media, $set, $locale);

        return is_string($url) && $url !== '' ? $url : null;
    }

    private function optionImageUrl(ContentItemOption $option, ContentSet $set, ?string $locale): ?string
    {
        $url = $this->games->questionImageUrl($option->media, $set, $locale);

        return is_string($url) && $url !== '' ? $url : null;
    }
}
