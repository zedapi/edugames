<?php

namespace App\Http\Controllers;

use App\Services\Maths\MathsContent;
use App\Services\Maths\MathsGameButton;
use App\Support\Localization;
use App\Support\StructuredData;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\View\View;

class MathsController extends Controller
{
    private const LANGUAGE = 'uz';

    private const PUBLISHER = 'EduGames.uz';

    public function topic(Request $request, string $locale, string $slug, MathsContent $content, MathsGameButton $button): View
    {
        abort_unless($locale === self::LANGUAGE, 404);

        $lesson = $content->topic($slug);
        abort_if($lesson === null, 404);

        $preview = ($lesson['published'] ?? false) !== true;
        abort_if($preview && ! $request->user()?->can('manage-blog'), 404);

        $pictures = $content->pictures();
        $breadcrumbs = [
            ['name' => (string) __('navigation.home'), 'url' => route('home', ['locale' => $locale])],
            ['name' => (string) $lesson['heading'], 'url' => route('maths.topic', ['locale' => $locale, 'slug' => $slug])],
        ];
        $title = $lesson['title'].' - '.self::PUBLISHER;

        return view('pages.maths.topic', [
            'title' => $title,
            'seo' => $this->seo($lesson, $title, $pictures[$lesson['hero']['picture']['file'] ?? '']['url'] ?? null, $breadcrumbs, $preview),
            'lesson' => $lesson,
            'preview' => $preview,
            'neighbours' => $content->neighbours($lesson, $preview),
            'buttons' => array_map(
                fn (array $game): array => $button->resolve($game, (int) ($lesson['grades'][0] ?? 0)),
                array_values($lesson['games'] ?? []),
            ),
            'pictures' => $pictures,
            'breadcrumbs' => $breadcrumbs,
        ]);
    }

    /**
     * @param  array<string, mixed>  $lesson
     * @param  list<array{name: string, url: string}>  $breadcrumbs
     * @return array<string, mixed>
     */
    private function seo(array $lesson, string $title, ?string $picture, array $breadcrumbs, bool $preview): array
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
            'json_ld' => [$article, StructuredData::breadcrumbList($breadcrumbs)],
        ];

        if ($preview) {
            $seo['robots'] = 'noindex, nofollow';
        }

        return $seo;
    }
}
