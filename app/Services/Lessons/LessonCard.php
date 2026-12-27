<?php

namespace App\Services\Lessons;

use App\Models\Lesson;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

final readonly class LessonCard
{
    public const SUBJECTS = ['matematika', 'ona_tili', 'oqish_savodxonligi'];

    private const PICTURES = 'images/lessons/';

    private const PICTURE_NAME = '/\A[a-z0-9-]+\.webp\z/';

    public function __construct(
        public int $id,
        public string $slug,
        public string $title,
        public string $summary,
        public int $grade,
        public string $subject,
        public string $subjectName,
        public int $quarter,
        public ?int $position,
        public int $minutes,
        public int $slides,
        public bool $draft,
        public ?Carbon $publishedAt,
        private ?string $picture,
    ) {}

    public static function from(Lesson $lesson, ?string $picture): self
    {
        $subject = (string) $lesson->subject?->getAttribute('code');

        return new self(
            id: (int) $lesson->getKey(),
            slug: $lesson->slug,
            title: $lesson->title,
            summary: $lesson->summary,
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
            publishedAt: $lesson->published_at,
            picture: $picture !== null && preg_match(self::PICTURE_NAME, $picture) === 1 ? $picture : null,
        );
    }

    public function url(): string
    {
        return route('lessons.show', ['locale' => LessonCatalog::LANGUAGE, 'slug' => $this->slug]);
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
     * @return list<string>
     */
    public function place(): array
    {
        return [
            (string) __('lessons.page.grade', ['number' => $this->grade]),
            Str::lcfirst($this->subjectName),
            (string) __('lessons.page.quarter', ['number' => $this->quarter]),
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
            $this->quarter,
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
