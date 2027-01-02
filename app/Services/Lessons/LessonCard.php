<?php

namespace App\Services\Lessons;

use App\Models\Lesson;
use App\Support\LessonText;
use App\Support\PlayCount;
use Carbon\CarbonInterface;

final readonly class LessonCard
{
    public const SUBJECTS = ['matematika', 'ona_tili', 'oqish_savodxonligi'];

    public const AUTHOR = 'EduGames.uz';

    private const PICTURES = 'images/lessons/';

    private const PICTURE_NAME = '/\A[a-z0-9-]+\.webp\z/';

    public function __construct(
        public int $id,
        public string $slug,
        public string $language,
        public string $title,
        public string $summary,
        public int $grade,
        public string $subject,
        public string $subjectName,
        public ?int $quarter,
        public ?int $position,
        public int $minutes,
        public int $slides,
        public bool $draft,
        public ?CarbonInterface $updatedAt,
        private ?string $picture,
    ) {}

    public static function from(Lesson $lesson, mixed $art, mixed $key): self
    {
        $cover = is_array($art) && is_string($key) && is_array($art[$key] ?? null) ? $art[$key] : [];
        $picture = $cover['file'] ?? null;
        $subject = (string) $lesson->subject?->getAttribute('code');

        return new self(
            id: (int) $lesson->getKey(),
            slug: $lesson->slug,
            language: $lesson->language,
            title: LessonText::grouped($lesson->title),
            summary: LessonText::grouped($lesson->summary),
            grade: (int) $lesson->grade?->getAttribute('number'),
            subject: $subject,
            subjectName: in_array($subject, self::SUBJECTS, true)
                ? (string) __('lessons.page.subjects.'.$subject)
                : (string) $lesson->subject?->getAttribute('name'),
            quarter: $lesson->quarter,
            position: $lesson->position,
            minutes: $lesson->minutes,
            slides: $lesson->slides_count,
            draft: $lesson->status !== Lesson::STATUS_PUBLISHED,
            updatedAt: $lesson->updated_at,
            picture: is_string($picture) && preg_match(self::PICTURE_NAME, $picture) === 1 ? $picture : null,
        );
    }

    public function url(): string
    {
        return route('lessons.show', ['locale' => $this->language, 'slug' => $this->slug]);
    }

    /**
     * @param  array<string, string>  $query
     */
    public function presentUrl(array $query = []): string
    {
        return route('lessons.present', ['locale' => $this->language, 'slug' => $this->slug, ...$query]);
    }

    public function cover(): ?string
    {
        return $this->existing(self::PICTURES);
    }

    public function smallCover(): ?string
    {
        return $this->existing(self::PICTURES.'cards/');
    }

    /**
     * @return array<string, string>
     */
    public function chips(int $opens): array
    {
        return [
            'presentation' => (string) __('lessons.page.slides', ['count' => $this->slides]),
            'clock' => (string) __('lessons.page.minutes', ['count' => $this->minutes]),
            'play-circle' => PlayCount::label($opens, 'lessons.page.opens'),
            'layer-group' => (string) __('lessons.page.grade', ['number' => $this->grade]),
            'book-open' => $this->subjectName,
            ...($this->quarter === null ? [] : ['calendar' => (string) __('lessons.page.quarter', ['number' => $this->quarter])]),
        ];
    }

    /**
     * @return array<int, int>
     */
    public function order(): array
    {
        $subject = array_search($this->subject, self::SUBJECTS, true);

        return [
            $this->grade,
            $this->quarter ?? 0,
            $this->position === null ? 1 : 0,
            $this->position ?? 0,
            $subject === false ? count(self::SUBJECTS) : $subject,
            $this->id,
        ];
    }

    private function existing(string $folder): ?string
    {
        return $this->picture !== null && is_file(public_path($folder.$this->picture))
            ? asset($folder.$this->picture)
            : null;
    }
}
