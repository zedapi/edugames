<?php

namespace App\Services\Games\Projection;

/**
 * One question reduced to the parts every game has in common: something shown
 * to the player, one right answer, the wrong options the author wrote for it,
 * and optionally the bucket the item belongs to (a grouping group, a jeopardy
 * category, a ticket).
 */
final readonly class CanonicalItem
{
    /**
     * @param  list<string>  $authoredDistractors
     */
    public function __construct(
        public int $sourceId,
        public string $promptType,
        public string $promptText,
        public ?string $promptImageUrl = null,
        public string $answerType = 'text',
        public string $answerText = '',
        public ?string $answerImageUrl = null,
        public ?bool $booleanAnswer = null,
        public ?string $bucket = null,
        public array $authoredDistractors = [],
        public ?string $promptImageKey = null,
    ) {}

    public function hasRenderablePrompt(): bool
    {
        return $this->promptType === 'image'
            ? ($this->promptImageUrl ?? '') !== ''
            : $this->promptText !== '';
    }

    public function hasRenderableAnswer(): bool
    {
        return $this->answerType === 'image'
            ? ($this->answerImageUrl ?? '') !== ''
            : $this->answerText !== '';
    }

    public function isBoolean(): bool
    {
        return $this->booleanAnswer !== null;
    }

    public function hasTextAnswer(): bool
    {
        return $this->answerType === 'text' && $this->answerText !== '';
    }

    /**
     * The prompt as a single display string. Image prompts fall back to their
     * caption so a text-only target still has something to show.
     */
    public function promptLabel(): string
    {
        return $this->promptText;
    }

    public function answerLabel(): string
    {
        return $this->answerText;
    }

    public function comparableAnswer(): string
    {
        return mb_strtolower(trim($this->answerText));
    }

    /**
     * @return array<string, string>
     */
    public function authoredWrongOptions(): array
    {
        $correct = $this->comparableAnswer();
        $options = [];

        foreach ($this->authoredDistractors as $text) {
            $key = mb_strtolower(trim($text));

            if ($key !== '' && $key !== $correct) {
                $options[$key] = $text;
            }
        }

        return $options;
    }
}
