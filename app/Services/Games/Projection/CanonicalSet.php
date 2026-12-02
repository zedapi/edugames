<?php

namespace App\Services\Games\Projection;

use App\Models\ContentSet;

final readonly class CanonicalSet
{
    /**
     * @param  list<CanonicalItem>  $items
     * @param  list<string>  $buckets
     */
    public function __construct(
        public ContentSet $set,
        public string $sourceGameKey,
        public array $items,
        public array $buckets = [],
        public ?int $sourceCount = null,
        public string $groupingMode = '',
    ) {}

    public function count(): int
    {
        return count($this->items);
    }

    public function sourceItemCount(): int
    {
        return $this->sourceCount ?? $this->count();
    }

    /**
     * @param  list<CanonicalItem>  $items
     */
    public function narrowedTo(array $items, string $groupingMode = ''): self
    {
        return new self($this->set, $this->sourceGameKey, $items, $this->buckets, $this->sourceItemCount(), $groupingMode);
    }

    public function hasBuckets(): bool
    {
        return $this->buckets !== [];
    }

    /**
     * Distinct answer values, which is what a target that partitions on the
     * answer (grouping) would turn into groups.
     *
     * @return list<string>
     */
    public function distinctAnswers(): array
    {
        $seen = [];

        foreach ($this->items as $item) {
            $key = $item->comparableAnswer();

            if ($key !== '' && ! array_key_exists($key, $seen)) {
                $seen[$key] = $item->answerLabel();
            }
        }

        return array_values($seen);
    }

    /**
     * True when every bucket holds the same number of items — the shape a
     * jeopardy board needs, since its grid must be exactly full.
     */
    public function bucketsAreBalanced(): bool
    {
        if (! $this->hasBuckets()) {
            return false;
        }

        $counts = [];

        foreach ($this->items as $item) {
            $bucket = $item->bucket ?? '';
            $counts[$bucket] = ($counts[$bucket] ?? 0) + 1;
        }

        if (count($counts) !== count($this->buckets)) {
            return false;
        }

        return count(array_unique(array_values($counts))) === 1;
    }

    public function itemsPerBucket(): int
    {
        return $this->hasBuckets() && $this->count() % count($this->buckets) === 0
            ? intdiv($this->count(), count($this->buckets))
            : 0;
    }
}
