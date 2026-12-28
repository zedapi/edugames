<?php

namespace App\Http\Controllers;

use App\Models\Lesson;
use App\Services\Lessons\LessonAccess;
use App\Services\Lessons\LessonCard;
use App\Services\Lessons\LessonCatalog;
use App\Services\Lessons\LessonRatings;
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
    private const PUBLISHER = 'EduGames.uz';

    public function index(Request $request, string $locale, LessonCatalog $catalog, LessonAccess $access): View
    {
        abort_unless($locale === LessonCatalog::LANGUAGE, 404);

        $lessons = $catalog->listed($request->user());
        abort_if($lessons === [], 404);

        $published = array_values(array_filter($lessons, fn (LessonCard $lesson): bool => ! $lesson->draft));
        $grade = (int) $this->choice($request, 'grade', array_map(strval(...), range(1, 11)));
        $subject = $this->choice($request, 'subject', LessonCard::SUBJECTS);
        $chosen = $grade !== 0 || $subject !== '';
        $newest = $chosen ? null : $this->newest($published);
        $address = route('lessons.index', ['locale' => $locale]);

        return view('pages.lessons.index', [
            'title' => __('lessons.page.title'),
            'seo' => [
                'title' => __('lessons.page.seo_title').' - '.self::PUBLISHER,
                'description' => __('lessons.page.description'),
                'canonical' => $address,
                ...($chosen || $request->hasAny(['grade', 'subject']) || ! $catalog->opensSection() ? ['robots' => 'noindex, follow'] : []),
            ],
            'choices' => $this->choices($published, $grade, $subject, $address),
            'newest' => $newest,
            'lessons' => array_values(array_filter($lessons, fn (LessonCard $lesson): bool => $lesson !== $newest
                && ($grade === 0 || $lesson->grade === $grade)
                && ($subject === '' || $lesson->subject === $subject))),
            'empty' => $grade !== 0 && ! in_array($grade, array_column($published, 'grade'), true) ? 'empty_grade' : 'empty_subject',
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
    ): Response {
        abort_unless($locale === LessonCatalog::LANGUAGE, 404);

        $lesson = $catalog->find($slug, $request->user());
        abort_if($lesson === null, 404);

        $card = $catalog->card($lesson);
        $full = $access->hasFull($request->user());
        $article = $lesson->article === null ? null : $maths->topic($lesson->article);
        $title = __('lessons.page.lesson_title', [
            'title' => $card->title,
            'grade' => $card->grade,
            'subject' => Str::lcfirst($card->subjectName),
        ]);

        $response = response()->view('pages.lessons.show', [
            'title' => $title,
            'seo' => $this->seo($lesson, $card, $title, ! $catalog->opensSection(), $card->slides <= $access->openSlides()),
            'lesson' => $lesson,
            'card' => $card,
            'full' => $full,
            'slides' => $access->slides($request->user(), $lesson),
            'questions' => count(array_filter(
                (array) ($lesson->document['slides'] ?? []),
                fn (mixed $slide): bool => ($slide['kind'] ?? null) === 'quiz',
            )),
            'sections' => array_values(array_filter((array) ($lesson->document['sections'] ?? []), 'is_string')),
            'article' => ($article['published'] ?? false) === true ? $article : null,
            'game' => $this->game($lesson, $card, $button),
            'neighbours' => $catalog->neighbours($lesson),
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
     * @param  list<LessonCard>  $published
     */
    private function newest(array $published): ?LessonCard
    {
        usort($published, fn (LessonCard $first, LessonCard $second): int => [$second->publishedAt, $second->id] <=> [$first->publishedAt, $first->id]);

        return $published[0] ?? null;
    }

    /**
     * @param  list<LessonCard>  $published
     * @return array{grade: list<array{name: string, url: string, current: bool}>, subject: list<array{name: string, url: string, current: bool}>}
     */
    private function choices(array $published, int $grade, string $subject, string $address): array
    {
        $subjects = [];

        foreach ($published as $lesson) {
            $subjects[$lesson->grade][] = $lesson->subject;
        }

        $link = function (int $grade, string $subject) use ($address): string {
            $query = http_build_query(array_filter(['grade' => $grade, 'subject' => $subject]));

            return $address.($query === '' ? '' : '?'.$query);
        };
        $offered = array_values(array_intersect(LessonCard::SUBJECTS, $grade === 0 ? array_merge(...array_values($subjects)) : $subjects[$grade] ?? []));
        $grades = array_map(fn (int $number): array => [
            'name' => (string) __('lessons.page.grade', ['number' => $number]),
            'url' => $link($number, in_array($subject, $subjects[$number], true) ? $subject : ''),
            'current' => $grade === $number,
        ], array_keys($subjects));

        return [
            'grade' => count($grades) < 2 ? [] : [
                ['name' => (string) __('lessons.page.every_grade'), 'url' => $link(0, $subject), 'current' => $grade === 0],
                ...$grades,
            ],
            'subject' => count($offered) < 2 ? [] : [
                ['name' => (string) __('lessons.page.every_subject'), 'url' => $link($grade, ''), 'current' => $subject === ''],
                ...array_map(fn (string $code): array => [
                    'name' => (string) __('lessons.page.subjects.'.$code),
                    'url' => $link($grade, $code),
                    'current' => $subject === $code,
                ], $offered),
            ],
        ];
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

        $url = $button->resolve($game, $card->grade)['url'];

        return $url === route('games.tug-of-war.demo.play', ['locale' => LessonCatalog::LANGUAGE, 'slug' => 'math'])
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
                    ['name' => (string) __('navigation.home'), 'url' => route('home', ['locale' => LessonCatalog::LANGUAGE])],
                    ['name' => (string) __('lessons.page.title'), 'url' => route('lessons.index', ['locale' => LessonCatalog::LANGUAGE])],
                    ['name' => $lesson->title, 'url' => $card->url()],
                ]),
            ],
            ...match (true) {
                $card->draft => ['robots' => 'noindex, nofollow'],
                $hidden => ['robots' => 'noindex, follow'],
                default => [],
            },
        ];
    }
}
