<?php

namespace App\Services\Maths;

use App\Support\PlayCount;

final readonly class MathsTopicCard
{
    /**
     * @param  array{url: string, label: string, questions: int|null, plays: int|null}  $button
     */
    private function __construct(
        public string $slug,
        public string $title,
        public string $summary,
        public int $grade,
        public ?int $quarter,
        public bool $draft,
        public string $updatedAt,
        public ?string $cover,
        public array $button,
    ) {}

    /**
     * @param  array<string, mixed>  $topic
     * @param  array{url: string, label: string, questions: int|null, plays: int|null}  $button
     * @param  array<string, array{url: string, width: int, height: int}>  $pictures
     */
    public static function from(array $topic, array $button, array $pictures, bool $draft): self
    {
        return new self(
            slug: (string) $topic['slug'],
            title: (string) $topic['heading'],
            summary: str_replace('`', '', (string) ($topic['answer'][0] ?? '')),
            grade: (int) ($topic['grades'][0] ?? 0),
            quarter: isset($topic['quarter']) ? (int) $topic['quarter'] : null,
            draft: $draft,
            updatedAt: (string) ($topic['updated_at'] ?? ''),
            cover: $pictures[$topic['cover']['file'] ?? '']['url'] ?? null,
            button: $button,
        );
    }

    public function url(): string
    {
        return route('maths.topic', ['locale' => 'uz', 'slug' => $this->slug]);
    }

    public function playLabel(): string
    {
        return $this->button['plays'] === null ? $this->button['label'] : (string) __('games.play');
    }

    /**
     * @return array<string, string>
     */
    public function chips(): array
    {
        return array_filter([
            'article' => $this->button['questions'] === null ? null : trans_choice('games.questions_count', $this->button['questions'], ['count' => $this->button['questions']]),
            'play-circle' => $this->button['plays'] === null ? null : PlayCount::label($this->button['plays']),
            'layer-group' => (string) __('maths.grade', ['number' => $this->grade]),
            'book-open' => (string) __('maths.title'),
            'calendar' => $this->quarter === null ? null : (string) __('maths.quarter', ['number' => $this->quarter]),
        ]);
    }

    /**
     * @return array<int, int|string>
     */
    public function rank(): array
    {
        return [$this->button['plays'] === null ? 0 : 1, $this->button['plays'] ?? 0, $this->updatedAt];
    }
}
