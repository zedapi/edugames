<?php

namespace App\Services\Lessons;

use App\Models\Lesson;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class LessonCatalog
{
    private const SECTION_FROM = 3;

    private const COUNT_KEY = 'lessons:published-count:';

    private const COUNT_SECONDS = 60;

    private const MORE_LESSONS = 2;

    public function enabled(): bool
    {
        return (bool) config('edugames.lessons.enabled', false);
    }

    public function find(string $language, string $slug, ?User $user): ?Lesson
    {
        if (! $this->enabled()) {
            return null;
        }

        return $this->visible($language, $slug, $user)->first();
    }

    /**
     * @return Builder<Lesson>
     */
    private function visible(string $language, string $slug, ?User $user): Builder
    {
        $query = Lesson::query()->forLanguage($language)->where('slug', $slug);

        return $user?->can('manage-lessons')
            ? $query->whereIn('status', [Lesson::STATUS_DRAFT, Lesson::STATUS_PUBLISHED])
            : $query->published();
    }

    public function published(string $language, string $slug): ?Lesson
    {
        return $this->enabled()
            ? Lesson::query()->forLanguage($language)->where('slug', $slug)->published()->select(['id', 'status', 'published_at'])->first()
            : null;
    }

    /**
     * @return list<LessonCard>
     */
    public function listed(string $language, ?User $user): array
    {
        if (! $this->enabled()) {
            return [];
        }

        $query = Lesson::query()->forLanguage($language);

        return $this->cards($user?->can('manage-lessons')
            ? $query->whereIn('status', [Lesson::STATUS_DRAFT, Lesson::STATUS_PUBLISHED])
            : $query->published());
    }

    public function card(Lesson $lesson): LessonCard
    {
        $lesson->loadMissing(['grade', 'subject']);
        $document = $lesson->document;

        return LessonCard::from($lesson, $document['art'] ?? null, $document['slides'][0]['art'] ?? null);
    }

    /**
     * @return list<LessonCard>
     */
    public function neighbours(Lesson $lesson): array
    {
        $cards = $this->cards(Lesson::query()
            ->forLanguage($lesson->language)
            ->where('grade_id', $lesson->grade_id)
            ->where(fn (Builder $query) => $query
                ->where('id', $lesson->getKey())
                ->orWhere(fn (Builder $other) => $other->published())));
        $at = (int) array_search($lesson->getKey(), array_column($cards, 'id'), true);

        $near = [...array_slice($cards, $at + 1), ...array_reverse(array_slice($cards, 0, $at))];

        if (count($near) < self::MORE_LESSONS) {
            $grade = $cards[$at]->grade;
            $others = $this->cards(Lesson::query()->forLanguage($lesson->language)->published()->where('grade_id', '!=', $lesson->grade_id));
            usort($others, fn (LessonCard $first, LessonCard $second): int => abs($first->grade - $grade) <=> abs($second->grade - $grade));
            $near = [...$near, ...$others];
        }

        return array_slice($near, 0, self::MORE_LESSONS);
    }

    public function forArticle(string $article): ?LessonCard
    {
        return $this->enabled()
            ? $this->cards(Lesson::query()->forLanguage(LessonNotation::BASE)->published()->where('article', $article))[0] ?? null
            : null;
    }

    /**
     * @return array<string, string>
     */
    public function translations(string $language, string $slug, ?User $user): array
    {
        $seen = request()->attributes;
        $name = "lessons.translations.{$language}.{$slug}";

        if (! $seen->has($name)) {
            $key = $this->enabled() ? $this->visible($language, $slug, $user)->first(['source', 'language', 'counterpart'])?->counterpartKey() : null;
            $seen->set($name, $key === null ? [] : Lesson::query()
                ->published()
                ->where(fn (Builder $query) => $query
                    ->where(fn (Builder $base) => $base->where('source', $key)->where('language', LessonNotation::BASE))
                    ->orWhere('counterpart', $key))
                ->pluck('slug', 'language')
                ->all());
        }

        return $seen->get($name);
    }

    /**
     * @return list<string>
     */
    public function openLanguages(): array
    {
        return array_values(array_filter(LessonNotation::LANGUAGES, $this->opensSection(...)));
    }

    /**
     * @param  list<string>  $open
     */
    public function sitemapVersion(array $open): string
    {
        if ($open === []) {
            return '';
        }

        $state = Lesson::query()->whereIn('language', $open)->published()->toBase()
            ->selectRaw('language, COUNT(*) AS total, SUM(id) AS ids, MAX(updated_at) AS changed')
            ->groupBy('language')->orderBy('language')
            ->get();

        return substr(hash('sha256', (string) json_encode($state)), 0, 12);
    }

    public function publishedCount(string $language): int
    {
        try {
            return (int) Cache::remember(self::COUNT_KEY.$language, self::COUNT_SECONDS, fn (): int => $this->countPublished($language));
        } catch (Throwable $exception) {
            $this->logCacheFailure($exception);

            return $this->countPublished($language);
        }
    }

    public function forgetPublishedCount(string $language): void
    {
        DB::afterCommit(function () use ($language): void {
            try {
                Cache::forget(self::COUNT_KEY.$language);
            } catch (Throwable $exception) {
                $this->logCacheFailure($exception);
            }
        });
    }

    public function opensSection(string $language): bool
    {
        return $this->enabled() && $this->publishedCount($language) >= self::SECTION_FROM;
    }

    public function atSectionMinimum(string $language): bool
    {
        return $this->enabled() && $this->countPublished($language) === self::SECTION_FROM;
    }

    private function countPublished(string $language): int
    {
        return Lesson::query()->forLanguage($language)->published()->count();
    }

    private function logCacheFailure(Throwable $exception): void
    {
        Log::warning('lessons.published_count.cache_failed', ['exception' => $exception::class]);
    }

    /**
     * @param  Builder<Lesson>  $query
     * @return list<LessonCard>
     */
    private function cards(Builder $query): array
    {
        return $query
            ->select(['id', 'slug', 'language', 'title', 'summary', 'grade_id', 'subject_id', 'quarter', 'position', 'minutes', 'slides_count', 'status', 'updated_at'])
            ->selectRaw("JSON_EXTRACT(document, '$.art') AS art, JSON_EXTRACT(document, '$.slides[0].art') AS cover")
            ->with(['grade:id,number', 'subject:id,code,name'])
            ->get()
            ->map(fn (Lesson $lesson): LessonCard => LessonCard::from(
                $lesson,
                json_decode((string) $lesson->getAttribute('art'), true),
                trim((string) $lesson->getAttribute('cover'), '"'),
            ))
            ->sort(fn (LessonCard $first, LessonCard $second): int => $first->order() <=> $second->order())
            ->values()
            ->all();
    }
}
