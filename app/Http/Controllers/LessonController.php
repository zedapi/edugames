<?php

namespace App\Http\Controllers;

use App\Models\Lesson;
use App\Services\Lessons\LessonAccess;
use App\Services\Lessons\LessonCard;
use App\Services\Lessons\LessonCatalog;
use App\Services\Lessons\LessonRatings;
use App\Services\Lessons\LessonStats;
use App\Services\Maths\MathsContent;
use App\Services\Maths\MathsGameButton;
use App\Support\Localization;
use App\Support\QueryParam;
use App\Support\StructuredData;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Str;
use Illuminate\View\View;

class LessonController extends Controller
{
    private const PUBLISHER = LessonCard::AUTHOR;

    public function index(Request $request, string $locale, LessonCatalog $catalog, LessonAccess $access, LessonStats $stats): View
    {
        $lessons = $catalog->listed($locale, $request->user());
        abort_if($lessons === [], 404);

        $published = array_values(array_filter($lessons, fn (LessonCard $lesson): bool => ! $lesson->draft));
        $grade = (int) $this->choice($request, 'grade', array_map(strval(...), range(1, 11)));
        $subject = $this->choice($request, 'subject', LessonCard::SUBJECTS);
        $chosen = $grade !== 0 || $subject !== '';
        $shown = array_values(array_filter($lessons, fn (LessonCard $lesson): bool => ($grade === 0 || $lesson->grade === $grade)
            && ($subject === '' || $lesson->subject === $subject)));
        $opens = $stats->opens($shown);
        $open = $catalog->opensSection($locale);

        return view('pages.lessons.index', [
            'title' => __('lessons.page.title'),
            'seo' => [
                'title' => __('lessons.page.seo_title').' - '.self::PUBLISHER,
                'description' => __('lessons.page.description'),
                'canonical' => route('lessons.index', ['locale' => $locale]),
                ...($chosen || $request->hasAny(['grade', 'subject']) || ! $open ? ['robots' => 'noindex, follow'] : []),
                'alternates' => $open,
            ],
            'gradeOptions' => $this->grades($published, $grade),
            'subjectCatalog' => $this->subjects($published),
            'selectedGradeId' => $grade === 0 ? '' : (string) $grade,
            'selectedSubjectId' => $subject,
            'appliedLabels' => $subject === '' ? [] : ['subject' => __('lessons.page.subjects.'.$subject)],
            'lessons' => $this->mostOpened($shown, $opens),
            'opens' => $opens,
            'openSlides' => $access->hasFull($request->user()) ? null : $access->openSlides(),
        ]);
    }

    public function show(
        Request $request,
        string $locale,
        string $slug,
        LessonCatalog $catalog,
        LessonAccess $access,
        MathsContent $maths,
        MathsGameButton $button,
        LessonRatings $ratings,
        LessonStats $stats,
    ): Response {
        $lesson = $catalog->find($locale, $slug, $request->user())?->shown();
        abort_if($lesson === null, 404);

        $card = $catalog->card($lesson);
        $full = $access->hasFull($request->user());
        $article = $lesson->article === null ? null : $maths->topic($lesson->article);
        $neighbours = $catalog->neighbours($lesson);
        $title = __('lessons.page.lesson_title', [
            'title' => $card->title,
            'grade' => $card->grade,
            'subject' => $locale === 'de' ? $card->subjectName : Str::lcfirst($card->subjectName),
        ]);

        $response = response()->view('pages.lessons.show', [
            'title' => $title,
            'seo' => $this->seo($lesson, $card, $title, ! $catalog->opensSection($locale), $card->slides <= $access->openSlides()),
            'lesson' => $lesson,
            'card' => $card,
            'full' => $full,
            'slides' => $access->slides($request->user(), $lesson),
            'sections' => array_values(array_filter((array) ($lesson->document['sections'] ?? []), 'is_string')),
            'article' => $maths->isPublic($article) ? $article : null,
            'game' => $this->game($lesson, $card, $button),
            'neighbours' => $neighbours,
            'opens' => $stats->opens([$card, ...$neighbours]),
            'rating' => $ratings->forLesson($lesson),
        ]);

        return $full ? $response->header('Cache-Control', 'private, no-store') : $response;
    }

    /**
     * @param  list<string>  $known
     */
    private function choice(Request $request, string $key, array $known): string
    {
        $value = QueryParam::string($request, $key);

        return in_array($value, $known, true) ? $value : '';
    }

    /**
     * @param  list<LessonCard>  $lessons
     * @param  array<int, int>  $opens
     * @return list<LessonCard>
     */
    private function mostOpened(array $lessons, array $opens): array
    {
        $rank = fn (LessonCard $lesson): array => [$opens[$lesson->id] ?? 0, $lesson->updatedAt?->getTimestamp() ?? 0, $lesson->id];
        usort($lessons, fn (LessonCard $first, LessonCard $second): int => $rank($second) <=> $rank($first));

        return $lessons;
    }

    /**
     * @param  list<LessonCard>  $published
     * @return list<array{id: int, name: string}>
     */
    private function grades(array $published, int $chosen): array
    {
        $numbers = array_unique(array_filter([...array_column($published, 'grade'), $chosen]));
        sort($numbers);

        return array_map(fn (int $number): array => [
            'id' => $number,
            'name' => (string) __('lessons.page.grade', ['number' => $number]),
        ], $numbers);
    }

    /**
     * @param  list<LessonCard>  $published
     * @return list<array{id: string, name: string, grade_ids: list<int>}>
     */
    private function subjects(array $published): array
    {
        $grades = [];

        foreach ($published as $lesson) {
            $grades[$lesson->subject][$lesson->grade] = $lesson->grade;
        }

        return array_map(fn (string $code): array => [
            'id' => $code,
            'name' => (string) __('lessons.page.subjects.'.$code),
            'grade_ids' => array_values($grades[$code]),
        ], array_values(array_intersect(LessonCard::SUBJECTS, array_keys($grades))));
    }

    /**
     * @return array{url: string, questions: int}|null
     */
    private function game(Lesson $lesson, LessonCard $card, MathsGameButton $button): ?array
    {
        $game = collect((array) ($lesson->document['slides'] ?? []))->firstWhere('kind', 'game')['game'] ?? null;

        if (! is_array($game)) {
            return null;
        }

        $url = $button->resolve($game, $card->grade, $lesson->language)['url'];

        return $url === route('games.tug-of-war.demo.play', ['locale' => $lesson->language, 'slug' => 'math'])
            ? null
            : ['url' => $url, 'questions' => (int) ($game['questions'] ?? 0)];
    }

    /**
     * @return array<string, mixed>
     */
    private function seo(Lesson $lesson, LessonCard $card, string $title, bool $hidden, bool $free): array
    {
        $address = Localization::configuredAbsoluteUrl($card->url());
        $image = $card->cover() === null ? null : Localization::configuredAbsoluteUrl($card->cover());
        $publisher = ['@type' => 'Organization', 'name' => self::PUBLISHER];

        return [
            'title' => $title,
            'description' => $lesson->summary,
            'canonical' => $card->url(),
            'image' => $image,
            'json_ld' => [
                array_filter([
                    '@context' => 'https://schema.org',
                    '@type' => 'LearningResource',
                    'name' => $lesson->title,
                    'description' => $lesson->summary,
                    'url' => $address,
                    'image' => $image,
                    'inLanguage' => $lesson->language,
                    'learningResourceType' => 'Presentation',
                    'educationalLevel' => (string) __('lessons.page.grade', ['number' => $card->grade]),
                    'about' => $card->subjectName,
                    'timeRequired' => 'PT'.$lesson->minutes.'M',
                    'isAccessibleForFree' => $free,
                    'datePublished' => $lesson->published_at?->toAtomString(),
                    'dateModified' => $lesson->published_at === null ? null : $lesson->updated_at?->toAtomString(),
                    'author' => $publisher,
                    'publisher' => $publisher,
                ], fn (mixed $value): bool => $value !== null),
                StructuredData::breadcrumbList([
                    ['name' => (string) __('navigation.home'), 'url' => route('home', ['locale' => $lesson->language])],
                    ['name' => (string) __('lessons.page.title'), 'url' => route('lessons.index', ['locale' => $lesson->language])],
                    ['name' => $lesson->title, 'url' => $card->url()],
                ]),
            ],
            ...match (true) {
                $card->draft => ['robots' => 'noindex, nofollow', 'alternates' => false],
                $hidden => ['robots' => 'noindex, follow', 'alternates' => false],
                $lesson->counterpartKey() === null => ['alternates' => false],
                default => [],
            },
        ];
    }
}
