<?php

namespace App\Http\Controllers;

use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\ContentSet;
use App\Models\Lesson;
use App\Models\LibraryBook;
use App\Models\SavedItem;
use App\Models\VideoLesson;
use App\Services\Games\GameContentService;
use App\Services\Games\GameHubCacheService;
use App\Services\Lessons\LessonCatalog;
use App\Services\Maths\MathsContent;
use App\Support\BannedAccounts;
use App\Support\BlogSupport;
use App\Support\ContentLanguages;
use App\Support\ContentSetRobots;
use App\Support\DatabaseReadiness;
use App\Support\LibrarySupport;
use App\Support\Localization;
use Carbon\CarbonImmutable;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Cache;
use Throwable;
use XMLWriter;

class SitemapController extends Controller
{
    private const LEGAL_PATH_DOCUMENTS = [
        '/public-offer' => 'offer',
        '/refund' => 'refund',
        '/privacy' => 'privacy',
        '/terms' => 'terms',
        '/cookies' => 'cookies',
    ];

    private const HUB_PATHS = [
        GameContentService::GAME_TUG_OF_WAR => '/games/tug-of-war',
        GameContentService::GAME_BARABAN => '/games/baraban',
        GameContentService::GAME_MATCH_PAIRS => '/games/match-pairs',
        GameContentService::GAME_GROUPING => '/games/grouping',
        GameContentService::GAME_JEOPARDY => '/games/jeopardy',
        GameContentService::GAME_TICKETS => '/games/tickets',
        GameContentService::GAME_TRUE_FALSE => '/games/true-false',
        GameContentService::GAME_ODD_ONE_OUT => '/games/odd-one-out',
    ];

    public function __construct(
        private readonly GameContentService $games,
        private readonly GameHubCacheService $hubCache,
    ) {}

    public function __invoke(MathsContent $maths, LessonCatalog $lessons): Response
    {
        // Regenerating the full multi-locale sitemap on every crawler hit is
        // expensive; cache the rendered XML for a short window.
        $version = $maths->version();
        $key = 'sitemap.xml'.app(BannedAccounts::class)->cacheSuffix().($version === '' ? '' : ':m'.$version);
        $lessonLanguages = $lessons->openLanguages();
        $lessonVersion = $lessons->sitemapVersion($lessonLanguages);
        $key .= $lessonVersion === '' ? '' : ':l'.$lessonVersion;
        $key .= ':g'.$this->hubCache->publicGeneration();
        $xml = Cache::remember($key, now()->addMinutes(30), fn (): string => $this->render($maths, $lessonLanguages));

        return response($xml, 200)
            ->header('Content-Type', 'application/xml')
            ->header('Cache-Control', 'public, max-age=1800');
    }

    /**
     * @param  list<string>  $lessonLanguages
     */
    private function render(MathsContent $maths, array $lessonLanguages): string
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
                '/games/odd-one-out',
                '/games/jeopardy',
                '/games/tickets',
                '/games/online',
                '/games/speed-reading',
                // The hub itself (`/games/online-quiz`) is deliberately absent: it lists the
                // signed-in author's own subjects and sends a guest to login, and a crawler is a
                // guest. The live page is what the old site had indexed here and answers a guest.
                '/games/online-quiz/live',
            ])
            ->when((bool) config('chess.enabled'), fn ($paths) => $paths->merge(['/games/chess', '/games/chess/ratings']))
            ->unique()
            ->values();

        $staticLastmod = $this->staticLastmod();

        foreach ($staticPaths as $path) {
            foreach (Localization::enabledLocales() as $locale) {
                $writeUrl((string) $path, $locale, $staticLastmod[(string) $path][$locale] ?? null);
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

        $topics = $maths->published();

        if ($topics !== []) {
            $dates = array_map(fn (array $topic): ?CarbonImmutable => self::versionDate($topic['updated_at'] ?? null), $topics);
            $writeUrl('/matematika', 'uz', max($dates));

            foreach ($topics as $place => $topic) {
                $writeUrl('/matematika/'.$topic['slug'], 'uz', $dates[$place]);
            }
        }

        foreach ($lessonLanguages as $language) {
            $lessons = Lesson::query()
                ->forLanguage($language)
                ->published()
                ->orderBy('id')
                ->get(['id', 'slug', 'updated_at']);
            $writeUrl('/lessons', $language, $lessons->max('updated_at'));

            foreach ($lessons as $lesson) {
                $writeUrl('/lessons/'.$lesson->slug, $language, $lesson->updated_at);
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
                    $writeUrl('/library/'.$book->active_slug, Localization::contentLocaleFor($book->language), $book->updated_at);
                });

            $newestBooks = LibraryBook::query()
                ->published()
                ->selectRaw('language, MAX(updated_at) as newest_updated_at')
                ->groupBy('language')
                ->pluck('newest_updated_at', 'language');

            foreach (Localization::enabledLocales() as $locale) {
                $language = Localization::normalize($locale);

                if (! ContentLanguages::isSupported($language) || ! $newestBooks->has($language)) {
                    continue;
                }

                $newestBook = $newestBooks->get($language);

                $writeUrl('/library', $locale, $newestBook ? CarbonImmutable::parse($newestBook) : null);
            }
        }

        if (DatabaseReadiness::table('video_lessons', 'video_lessons')) {
            foreach (Localization::enabledLocales() as $locale) {
                // Declared only where it has something to list; an empty listing is a thin page.
                if (! VideoLesson::query()->forLocale($locale)->published()->exists()) {
                    continue;
                }

                $newestLesson = VideoLesson::query()->forLocale($locale)->published()->max('updated_at');

                $writeUrl('/videos', $locale, $newestLesson ? CarbonImmutable::parse($newestLesson) : null);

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
                ->select(['id', 'uuid', 'language', 'config', 'updated_at'])
                ->where('type', GameContentService::SET_TYPE)
                ->where('status', 'published')
                ->publiclyVisible()
                ->whereNotNull('uuid')
                ->lazyById(500)
                ->each(function (ContentSet $set) use ($writeUrl): void {
                    if (! ContentSetRobots::isIndexed($set)) {
                        return;
                    }

                    $locale = Localization::contentSetLocale($set);
                    $writeUrl('/games/'.$set->uuid, $locale, $set->updated_at);
                });
        }

        $writer->endElement();
        $writer->endDocument();

        return $writer->outputMemory();
    }

    /**
     * A version label is free text in config, so it is a date only when it parses back
     * to the same day; a shape check alone passes `2026-13-45`, which Carbon then throws
     * on and takes `/sitemap.xml` down for the whole cache window.
     */
    private static function versionDate(mixed $version): ?CarbonImmutable
    {
        if (! is_string($version)) {
            return null;
        }

        try {
            $date = CarbonImmutable::createFromFormat('!Y-m-d', $version);
        } catch (Throwable) {
            return null;
        }

        return $date instanceof CarbonImmutable && $date->format('Y-m-d') === $version ? $date : null;
    }

    /**
     * A static path carries `lastmod` only where a real content timestamp exists: the
     * published legal version, the newest row a listing lists. The marketing pages
     * change with a release and have none, and an invented date is ignored by Google.
     *
     * @return array<string, array<string, CarbonImmutable>>
     */
    private function staticLastmod(): array
    {
        $locales = Localization::enabledLocales();
        $map = [];

        $everyLocale = function (string $path, $timestamp) use (&$map, $locales): void {
            if (! $timestamp) {
                return;
            }

            foreach ($locales as $locale) {
                $map[$path][$locale] = CarbonImmutable::parse($timestamp);
            }
        };

        foreach (self::LEGAL_PATH_DOCUMENTS as $path => $document) {
            $everyLocale($path, self::versionDate(config('legal.versions.'.$document)));
        }

        if (BlogSupport::isReady()) {
            foreach ($locales as $locale) {
                $newestPost = BlogPost::query()->forLocale($locale)->published()->max('updated_at');

                if ($newestPost) {
                    $map['/blog'][$locale] = CarbonImmutable::parse($newestPost);
                }
            }
        }

        if (DatabaseReadiness::table('saved_items', 'saved_items')) {
            $everyLocale('/materials/public', SavedItem::query()
                ->publiclyVisible()
                ->whereNull('deleted_at')
                ->max('updated_at'));
        }

        if (DatabaseReadiness::table('content_sets', 'content_sets')) {
            foreach (self::HUB_PATHS as $gameKey => $path) {
                $everyLocale($path, ContentSet::query()
                    ->where('type', GameContentService::SET_TYPE)
                    ->where('status', 'published')
                    ->publiclyVisible()
                    // The same game predicate the hub itself lists by, or the date is older
                    // than the page it dates.
                    ->where(function ($builder) use ($gameKey): void {
                        $builder
                            ->where('config->game_key', $gameKey)
                            ->orWhereJsonContains('config->supported_games', $gameKey);

                        if ($gameKey === GameContentService::GAME_TUG_OF_WAR) {
                            $builder->orWhereNull('config->game_key');
                        }
                    })
                    ->max('updated_at'));
            }
        }

        return $map;
    }
}
