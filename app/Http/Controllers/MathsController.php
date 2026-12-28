<?php

namespace App\Http\Controllers;

use App\Services\Lessons\LessonCatalog;
use App\Services\Maths\MathsContent;
use App\Services\Maths\MathsGameButton;
use App\Services\Maths\MathsTopicCard;
use App\Support\Localization;
use App\Support\QueryParam;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MathsController extends Controller
{
    private const LANGUAGE = 'uz';

    private const PUBLISHER = 'EduGames.uz';

    public function index(Request $request, string $locale, MathsContent $content, MathsGameButton $button): View
    {
        abort_unless($locale === self::LANGUAGE, 404);

        $published = $content->published();
        $editor = $request->user()?->can('manage-blog') ?? false;
        abort_if($published === [] && ! $editor, 404);

        $topics = $editor ? $content->topics() : $published;
        $chosen = QueryParam::string($request, 'grade');
        $grade = in_array($chosen, array_map(strval(...), range(1, 5)), true) ? (int) $chosen : 0;
        $shown = array_values(array_filter($topics, fn (array $topic): bool => $grade === 0 || $this->grade($topic) === $grade));
        $cards = $this->cards($content, $shown, $button->resolveMany(array_map($this->firstGame(...), $shown)));
        usort($cards, fn (MathsTopicCard $first, MathsTopicCard $second): int => $second->rank() <=> $first->rank());

        return view('pages.maths.index', [
            'title' => __('maths.title'),
            'seo' => [
                'title' => __('maths.seo_title').' - '.self::PUBLISHER,
                'description' => __('maths.description'),
                'canonical' => route('maths.index', ['locale' => $locale]),
                ...match (true) {
                    $published === [] => ['robots' => 'noindex, nofollow'],
                    $request->query->has('grade') => ['robots' => 'noindex, follow'],
                    default => [],
                },
            ],
            'draft' => $published === [],
            'gradeOptions' => $this->grades($topics, $grade),
            'selectedGradeId' => $grade === 0 ? '' : (string) $grade,
            'topics' => $cards,
        ]);
    }

    public function topic(Request $request, string $locale, string $slug, MathsContent $content, MathsGameButton $button, LessonCatalog $lessons): View
    {
        abort_unless($locale === self::LANGUAGE, 404);

        $lesson = $content->topic($slug);
        abort_if($lesson === null, 404);

        $preview = ! $content->isPublic($lesson);
        abort_if($preview && ! $request->user()?->can('manage-blog'), 404);

        $pictures = $content->pictures();
        $title = $lesson['title'].' - '.self::PUBLISHER;
        $neighbours = array_filter($content->neighbours($lesson, $preview));
        $shown = [$lesson, ...array_values($neighbours)];
        $buttons = $button->resolveMany([
            ...array_map($this->firstGame(...), $shown),
            ...array_map(fn (array $game): array => [$game, $this->grade($lesson)], array_slice($lesson['games'] ?? [], 1)),
        ]);
        $cards = $this->cards($content, $shown, $buttons);

        return view('pages.maths.topic', [
            'title' => $title,
            'seo' => $this->seo($lesson, $title, $pictures[$lesson['hero']['picture']['file'] ?? '']['url'] ?? null, $preview),
            'lesson' => $lesson,
            'card' => $cards[0],
            'buttons' => [$buttons[0], ...array_slice($buttons, count($shown))],
            'neighbours' => array_combine(array_keys($neighbours), array_slice($cards, 1)),
            'pictures' => $pictures,
            'deck' => $lessons->forArticle($slug),
        ]);
    }

    /**
     * @param  array<string, mixed>  $topic
     */
    private function grade(array $topic): int
    {
        return (int) ($topic['grades'][0] ?? 0);
    }

    /**
     * @param  array<string, mixed>  $topic
     * @return array{0: array<string, mixed>, 1: int}
     */
    private function firstGame(array $topic): array
    {
        return [$topic['games'][0] ?? [], $this->grade($topic)];
    }

    /**
     * @param  list<array<string, mixed>>  $topics
     * @param  list<array{url: string, label: string, questions: int|null, plays: int|null}>  $buttons
     * @return list<MathsTopicCard>
     */
    private function cards(MathsContent $content, array $topics, array $buttons): array
    {
        $pictures = $content->pictures();

        return array_map(
            fn (int $place): MathsTopicCard => MathsTopicCard::from($topics[$place], $buttons[$place], $pictures, ! $content->isPublic($topics[$place])),
            array_keys($topics),
        );
    }

    /**
     * @param  list<array<string, mixed>>  $topics
     * @return list<array{id: int, name: string}>
     */
    private function grades(array $topics, int $chosen): array
    {
        $numbers = array_unique(array_filter([...array_map($this->grade(...), $topics), $chosen]));
        sort($numbers);

        return array_map(fn (int $number): array => [
            'id' => $number,
            'name' => (string) __('maths.grade', ['number' => $number]),
        ], $numbers);
    }

    /**
     * @param  array<string, mixed>  $lesson
     * @return array<string, mixed>
     */
    private function seo(array $lesson, string $title, ?string $picture, bool $preview): array
    {
        $published = CarbonImmutable::parse((string) $lesson['published_at'])->toAtomString();
        $modified = CarbonImmutable::parse((string) $lesson['updated_at'])->toAtomString();
        $image = $picture === null ? null : Localization::configuredAbsoluteUrl($picture);
        $publisher = ['@type' => 'Organization', 'name' => self::PUBLISHER];

        $article = [
            '@context' => 'https://schema.org',
            '@type' => 'Article',
            'headline' => $lesson['title'],
            'description' => $lesson['description'],
            'inLanguage' => self::LANGUAGE,
            'datePublished' => $published,
            'dateModified' => $modified,
            'author' => $publisher,
            'publisher' => $publisher,
            'mainEntityOfPage' => Localization::configuredAbsoluteUrl(url()->current()),
        ];

        if ($image !== null) {
            $article['image'] = $image;
        }

        $seo = [
            'title' => $title,
            'description' => $lesson['description'],
            'type' => 'article',
            'article_published_time' => $published,
            'article_modified_time' => $modified,
            'image' => $image,
            'json_ld' => [$article],
        ];

        if ($preview) {
            $seo['robots'] = 'noindex, nofollow';
        }

        return $seo;
    }
}
