<?php

namespace App\Http\Controllers;

use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\ContentSet;
use App\Models\LibraryBook;
use App\Models\VideoLesson;
use App\Services\Games\GameContentService;
use App\Support\BlogSupport;
use App\Support\DatabaseReadiness;
use App\Support\LibrarySupport;
use App\Support\Localization;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use XMLWriter;

class SitemapController extends Controller
{
    public function __construct(private readonly GameContentService $games) {}

    public function __invoke(): Response
    {
        // Regenerating the full multi-locale sitemap on every crawler hit is
        // expensive; cache the rendered XML for a short window.
        $xml = Cache::remember('sitemap.xml', now()->addMinutes(30), fn (): string => $this->render());

        return response($xml, 200)
            ->header('Content-Type', 'application/xml')
            ->header('Cache-Control', 'public, max-age=1800');
    }

    private function render(): string
    {
        $writer = new XMLWriter;
        $writer->openMemory();
        $writer->startDocument('1.0', 'UTF-8');
        $writer->startElement('urlset');
        $writer->writeAttribute('xmlns', 'http://www.sitemaps.org/schemas/sitemap/0.9');

        $writeUrl = function (string $path, string $locale, $updatedAt = null) use ($writer): void {
            $writer->startElement('url');
            $writer->writeElement('loc', Localization::configuredAbsoluteUrl(Localization::path($path, $locale)));

            if ($updatedAt) {
                $writer->writeElement('lastmod', $updatedAt->toAtomString());
            }

            $writer->endElement();
        };

        $staticPaths = collect(config('edugames.seo.sitemap_paths', ['/']))
            ->merge([
                '/games',
                '/games/baraban',
                '/games/match-pairs',
                '/games/grouping',
                '/games/tug-of-war',
                '/games/true-false',
                '/games/jeopardy',
                '/games/tickets',
                '/games/online',
                // The hub itself (`/games/online-quiz`) is deliberately absent: it lists the
                // signed-in author's own subjects and sends a guest to login, and a crawler is a
                // guest. The live page is what the old site had indexed here and answers a guest.
                '/games/online-quiz/live',
                '/videos',
            ])
            ->unique()
            ->values();

        foreach ($staticPaths as $path) {
            foreach (Localization::enabledLocales() as $locale) {
                $writeUrl((string) $path, $locale);
            }
        }

        foreach (array_keys((array) config('games.free_games', [])) as $gameSlug) {
            foreach (Localization::enabledLocales() as $locale) {
                $writeUrl('/games/'.$gameSlug, $locale);
            }
        }

        foreach ($this->games->tugOfWarDemoCatalog() as $demo) {
            foreach (Localization::enabledLocales() as $locale) {
                $writeUrl('/games/tug-of-war/'.$demo['slug'], $locale);
            }
        }

        if (BlogSupport::isReady()) {
            foreach (Localization::enabledLocales() as $locale) {
                BlogCategory::query()
                    ->select(['id', 'slug', 'updated_at'])
                    ->forLocale($locale)
                    ->active()
                    ->whereHas('posts', fn ($query) => $query->forLocale($locale)->published())
                    ->lazyById(500)
                    ->each(function (BlogCategory $category) use ($writer, $locale): void {
                        $writer->startElement('url');
                        $writer->writeElement('loc', Localization::configuredAbsoluteUrl(Localization::path('/blog/category/'.$category->slug, $locale)));

                        if ($category->updated_at) {
                            $writer->writeElement('lastmod', $category->updated_at->toAtomString());
                        }

                        $writer->endElement();
                    });

                BlogPost::query()
                    ->select(['id', 'slug', 'updated_at'])
                    ->forLocale($locale)
                    ->published()
                    ->lazyById(500)
                    ->each(function (BlogPost $post) use ($writer, $locale): void {
                        $writer->startElement('url');
                        $writer->writeElement('loc', Localization::configuredAbsoluteUrl(Localization::path('/blog/'.$post->slug, $locale)));

                        if ($post->updated_at) {
                            $writer->writeElement('lastmod', $post->updated_at->toAtomString());
                        }

                        $writer->endElement();
                    });
            }
        }

        // A book is one row with one language, so it is emitted under its own language
        // only — not once per UI locale like the row-per-locale content above.
        if (LibrarySupport::isEnabled()) {
            LibraryBook::query()
                ->select(['id', 'active_slug', 'language', 'updated_at'])
                ->published()
                ->whereNotNull('active_slug')
                ->lazyById(500)
                ->each(function (LibraryBook $book) use ($writeUrl): void {
                    $writeUrl('/library/'.$book->active_slug, (string) $book->language, $book->updated_at);
                });
        }

        if (DatabaseReadiness::table('video_lessons', 'video_lessons')) {
            foreach (Localization::enabledLocales() as $locale) {
                VideoLesson::query()
                    ->select(['id', 'slug', 'updated_at'])
                    ->forLocale($locale)
                    ->published()
                    ->lazyById(500)
                    ->each(function (VideoLesson $lesson) use ($writeUrl, $locale): void {
                        $writeUrl('/videos/'.$lesson->slug, $locale, $lesson->updated_at);
                    });
            }
        }

        if (DatabaseReadiness::table('content_sets', 'content_sets')) {
            ContentSet::query()
                ->select(['id', 'uuid', 'language', 'updated_at'])
                ->where('type', GameContentService::SET_TYPE)
                ->where('status', 'published')
                ->where('visibility', GameContentService::VISIBILITY_PUBLIC)
                ->whereNotNull('uuid')
                ->lazyById(500)
                ->each(function (ContentSet $set) use ($writeUrl): void {
                    $locale = Localization::contentSetLocale($set);
                    $writeUrl('/games/'.$set->uuid, $locale, $set->updated_at);
                });
        }

        $writer->endElement();
        $writer->endDocument();

        return $writer->outputMemory();
    }
}
