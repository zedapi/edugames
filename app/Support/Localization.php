<?php

namespace App\Support;

use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\ContentSet;
use App\Models\VideoLesson;
use App\Services\Lessons\LessonCatalog;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class Localization
{
    public const CONTENT_SET_ROUTES = [
        'games.show',
        'games.tug-of-war.play',
        'games.baraban.play',
        'games.match-pairs.play',
        'games.grouping.play',
        'games.jeopardy.play',
        'games.tickets.play',
        'games.true-false.play',
        'games.odd-one-out.play',
    ];

    public static function enabled(): array
    {
        return config('localization.enabled', []);
    }

    public static function enabledLocales(): array
    {
        return array_keys(self::enabled());
    }

    public static function adminEnabled(): array
    {
        return config('localization.admin_enabled', [
            'uz' => self::enabled()['uz'] ?? ['name' => 'Uzbek', 'native' => "O'zbekcha"],
            'en' => self::enabled()['en'] ?? ['name' => 'English', 'native' => 'English'],
        ]);
    }

    public static function adminEnabledLocales(): array
    {
        return array_keys(self::adminEnabled());
    }

    public static function siteDefaultLocale(): string
    {
        $locale = trim((string) config('localization.site_default'));

        return $locale !== '' && self::isEnabled($locale) ? $locale : 'uz';
    }

    public static function defaultLocale(): string
    {
        // An empty `app.locale` is present, not missing, so `config()`'s own default
        // never fires and every built path would start `//` — a protocol-relative URL.
        // A configured locale that is not enabled fails the same way one step later,
        // because `path()` falls back here without re-checking what it gets.
        $locale = trim((string) config('app.locale'));

        return $locale !== '' && self::isEnabled($locale) ? $locale : 'uz';
    }

    public static function isEnabled(?string $locale): bool
    {
        return is_string($locale) && array_key_exists($locale, self::enabled());
    }

    public static function isAdminEnabled(?string $locale): bool
    {
        return is_string($locale) && array_key_exists($locale, self::adminEnabled());
    }

    public static function normalize(?string $locale): ?string
    {
        if (! is_string($locale) || $locale === '') {
            return null;
        }

        $locale = str_replace('_', '-', strtolower($locale));

        return explode('-', $locale)[0] ?? null;
    }

    public static function detect(Request $request): string
    {
        $routeLocale = self::normalize($request->route('locale'));
        $addressCarriesTheContentLanguage = self::isContentSetRouteOf($request);

        if (self::isEnabled($routeLocale) && ! $addressCarriesTheContentLanguage) {
            return $routeLocale;
        }

        // A per-request override is a client's statement about one response, so on a set route —
        // where the address is not the reader's choice either — only a kept choice decides (O-310).
        $readerLocale = $addressCarriesTheContentLanguage
            ? self::storedPreference($request)
            : self::readerPreference($request);

        if ($readerLocale !== null) {
            return $readerLocale;
        }

        if (self::isEnabled($routeLocale)) {
            return $routeLocale;
        }

        foreach ($request->getLanguages() as $language) {
            $acceptedLocale = self::normalize($language);

            if (self::isEnabled($acceptedLocale)) {
                return $acceptedLocale;
            }
        }

        return self::defaultLocale();
    }

    public static function detectAdmin(Request $request): string
    {
        $fallback = config('app.fallback_locale', 'en');
        $fallback = self::isAdminEnabled($fallback) ? $fallback : 'en';

        $user = $request->user();

        foreach (['locale', 'preferred_locale'] as $key) {
            $userLocale = self::normalize(data_get($user, $key));

            if (self::isAdminEnabled($userLocale)) {
                return $userLocale;
            }
        }

        $cookieLocale = self::normalize($request->cookie('locale'));

        if (self::isAdminEnabled($cookieLocale)) {
            return $cookieLocale;
        }

        foreach ($request->getLanguages() as $language) {
            $acceptedLocale = self::normalize($language);

            if (self::isAdminEnabled($acceptedLocale)) {
                return $acceptedLocale;
            }
        }

        return $fallback;
    }

    public static function isAdminRequest(Request $request): bool
    {
        return AdminSupport::isPanelRequest($request);
    }

    public static function path(string $path = '/', ?string $locale = null): string
    {
        $locale = self::normalize($locale) ?? app()->getLocale();

        if (! self::isEnabled($locale)) {
            $locale = self::defaultLocale();
        }

        $tail = trim($path, '/');

        if ($tail !== '') {
            $segments = explode('/', $tail);

            if (self::isEnabled($segments[0] ?? null)) {
                array_shift($segments);
            }

            $tail = implode('/', $segments);
        }

        return '/'.$locale.($tail !== '' ? '/'.$tail : '');
    }

    /**
     * The hreflang alternate for a locale, or null when the page has no translation there:
     * the switcher may drop a reader on the index, but an alternate pointing at an index that
     * never links back makes the whole cluster non-reciprocal (SEO-03).
     */
    public static function alternateUrlFor(string $locale): ?string
    {
        $url = self::currentUrlFor($locale, false, strict: true);

        return $url === '' ? null : $url;
    }

    public static function currentUrlFor(string $locale, bool $includeQuery = true, bool $strict = false): string
    {
        $locale = self::normalize($locale) ?? self::defaultLocale();

        if (! self::isEnabled($locale)) {
            $locale = self::defaultLocale();
        }

        $query = $includeQuery ? request()->query() : [];
        $routeName = request()->route()?->getName();

        if (in_array($routeName, self::CONTENT_SET_ROUTES, true)) {
            $localizedUrl = self::contentSetUrlFor($locale, $query, $strict, $routeName);

            if (is_string($localizedUrl)) {
                return $localizedUrl;
            }
        }

        $localizedUrl = match ($routeName) {
            'blog.category' => self::blogCategoryUrlFor($locale, $query, $strict),
            'blog.show' => self::blogPostUrlFor($locale, $query, $strict),
            'videos.show' => self::videoLessonUrlFor($locale, $query, $strict),
            'maths.index', 'maths.topic' => self::mathsUrlFor($locale, $query, $strict),
            'lessons.index', 'lessons.show', 'lessons.present' => self::lessonUrlFor($locale, $query, $strict),
            // A book exists in one language only, so every alternate points at the same
            // slug rather than at a translation that does not exist.
            'library.show', 'library.read' => self::librarySlugUrlFor($locale, $routeName),
            default => null,
        };

        if (is_string($localizedUrl)) {
            return $localizedUrl;
        }

        $url = url(self::path(request()->path(), $locale));

        return self::appendQuery($url, $query);
    }

    public static function configuredOrigin(): string
    {
        $publicOrigin = self::originFromUrl((string) config('app.public_url', ''));

        if ($publicOrigin !== '') {
            return $publicOrigin;
        }

        $configuredOrigin = self::originFromUrl((string) config('app.url', ''));
        $requestOrigin = self::requestOrigin();

        if ($requestOrigin !== '' && ($configuredOrigin === '' || self::isLocalOrigin($configuredOrigin))) {
            return $requestOrigin;
        }

        return $configuredOrigin !== '' ? $configuredOrigin : $requestOrigin;
    }

    public static function appOrigin(): string
    {
        $configuredOrigin = self::originFromUrl((string) config('app.url', ''));
        $requestOrigin = self::requestOrigin();

        if ($requestOrigin !== '' && ($configuredOrigin === '' || self::isLocalOrigin($configuredOrigin))) {
            return $requestOrigin;
        }

        return $configuredOrigin !== '' ? $configuredOrigin : self::configuredOrigin();
    }

    public static function configuredAbsoluteUrl(string $url): string
    {
        return self::absoluteUrlUsingOrigin($url, self::configuredOrigin());
    }

    public static function appAbsoluteUrl(string $url): string
    {
        return self::absoluteUrlUsingOrigin($url, self::appOrigin());
    }

    private static function originFromUrl(string $url): string
    {
        $value = trim($url);

        if ($value === '') {
            return '';
        }

        $parts = parse_url($value);

        if ($parts === false || ! isset($parts['scheme'], $parts['host'])) {
            return '';
        }

        $host = self::normalizeConfiguredHost((string) $parts['host']);

        return $parts['scheme'].'://'.$host.(isset($parts['port']) ? ':'.$parts['port'] : '');
    }

    private static function requestOrigin(): string
    {
        if (! app()->bound('request')) {
            return '';
        }

        $request = request();
        $host = trim((string) $request->getHost());

        if ($host === '') {
            return '';
        }

        return $request->getSchemeAndHttpHost();
    }

    private static function absoluteUrlUsingOrigin(string $url, string $origin): string
    {
        $value = trim($url);

        if ($value === '') {
            return $value;
        }

        $requestOrigin = self::requestOrigin();

        if ($origin === '') {
            return $value;
        }

        if (str_starts_with($value, '//')) {
            $scheme = parse_url($origin, PHP_URL_SCHEME);

            return ($scheme ? $scheme.':' : 'https:').$value;
        }

        $parts = parse_url($value);

        if ($parts === false) {
            return $value;
        }

        if (! isset($parts['scheme'], $parts['host'])) {
            return rtrim($origin, '/').'/'.ltrim($value, '/');
        }

        if ($requestOrigin !== '' && self::isLocalHost((string) $parts['host'])) {
            $path = $parts['path'] ?? '/';
            $query = isset($parts['query']) ? '?'.$parts['query'] : '';
            $fragment = isset($parts['fragment']) ? '#'.$parts['fragment'] : '';

            return rtrim($requestOrigin, '/').$path.$query.$fragment;
        }

        // A URL built from the request's own origin follows the configured origin whatever host
        // the request carried: a stray-host or bare-IP request must not self-canonicalise. A
        // foreign origin (a CDN, a provider page) passes through untouched.
        if ($requestOrigin !== '' && $origin !== $requestOrigin
            && self::originFromUrl($value) === self::originFromUrl($requestOrigin)) {
            $path = $parts['path'] ?? '/';
            $query = isset($parts['query']) ? '?'.$parts['query'] : '';
            $fragment = isset($parts['fragment']) ? '#'.$parts['fragment'] : '';

            return rtrim($origin, '/').$path.$query.$fragment;
        }

        if (! self::isLocalHost((string) $parts['host'])) {
            return $value;
        }

        $path = $parts['path'] ?? '/';
        $query = isset($parts['query']) ? '?'.$parts['query'] : '';
        $fragment = isset($parts['fragment']) ? '#'.$parts['fragment'] : '';

        return rtrim($origin, '/').$path.$query.$fragment;
    }

    private static function isLocalOrigin(string $origin): bool
    {
        $host = parse_url($origin, PHP_URL_HOST);

        return is_string($host) && self::isLocalHost($host);
    }

    private static function isLocalHost(string $host): bool
    {
        return in_array(trim(strtolower($host), '[]'), ['127.0.0.1', '::1', 'localhost'], true);
    }

    private static function normalizeConfiguredHost(string $host): string
    {
        if (self::isLocalHost($host)) {
            return 'localhost';
        }

        return $host;
    }

    private static function mathsUrlFor(string $locale, array $query, bool $strict = false): string
    {
        if ($locale === 'uz') {
            return self::appendQuery(url(self::path(request()->path(), $locale)), $query);
        }

        return $strict ? '' : self::appendQuery(url(self::path('/games/tug-of-war/math', $locale)), $query);
    }

    private static function lessonUrlFor(string $locale, array $query, bool $strict = false): string
    {
        $catalog = app(LessonCatalog::class);
        $current = (string) request()->route('locale');
        $slug = request()->route('slug');

        if ($strict && ! ($catalog->opensSection($locale) && $catalog->opensSection($current))) {
            return '';
        }

        if (is_string($slug) && $locale !== $current) {
            $found = $catalog->translations($current, $slug, request()->user())[$locale] ?? null;

            if ($found !== null) {
                return self::localizedRoute((string) request()->route()->getName(), ['locale' => $locale, 'slug' => $found], $query);
            }

            if ($strict) {
                return '';
            }

            return url(self::path($catalog->opensSection($locale) ? '/lessons' : '/games', $locale));
        }

        return $locale === $current || $catalog->opensSection($locale)
            ? self::appendQuery(url(self::path(request()->path(), $locale)), $query)
            : url(self::path('/games', $locale));
    }

    private static function blogCategoryUrlFor(string $locale, array $query, bool $strict = false): ?string
    {
        $slug = request()->route('slug');

        if (! is_string($slug) || $slug === '') {
            return null;
        }

        $category = BlogCategory::query()
            ->forLocale(app()->getLocale())
            ->active()
            ->where('slug', $slug)
            ->first();

        if (! $category) {
            return self::localizedRoute('blog.index', ['locale' => $locale], $query);
        }

        if ($category->locale === $locale) {
            return self::localizedRoute('blog.category', [
                'locale' => $locale,
                'slug' => $category->slug,
            ], $query);
        }

        $translated = self::translatedCategory($category, $locale);

        if (! $translated) {
            return $strict ? '' : self::localizedRoute('blog.index', ['locale' => $locale], $query);
        }

        return self::localizedRoute('blog.category', [
            'locale' => $locale,
            'slug' => $translated->slug,
        ], $query);
    }

    /**
     * A book is one row in one language: the same slug is correct under every UI locale,
     * so the switcher keeps the reader on the book instead of dropping them to the index.
     */
    private static function librarySlugUrlFor(string $locale, string $routeName): ?string
    {
        $slug = request()->route('slug');

        if (! is_string($slug) || $slug === '') {
            return null;
        }

        return self::localizedRoute($routeName, ['locale' => $locale, 'slug' => $slug], []);
    }

    private static function blogPostUrlFor(string $locale, array $query, bool $strict = false): ?string
    {
        $slug = request()->route('slug');

        if (! is_string($slug) || $slug === '') {
            return null;
        }

        $post = BlogPost::query()
            ->forLocale(app()->getLocale())
            ->published()
            ->where('slug', $slug)
            ->first();

        if (! $post) {
            return self::localizedRoute('blog.index', ['locale' => $locale], $query);
        }

        if ($post->locale === $locale) {
            return self::localizedRoute('blog.show', [
                'locale' => $locale,
                'slug' => $post->slug,
            ], $query);
        }

        $translated = self::translatedPost($post, $locale);

        if (! $translated) {
            return $strict ? '' : self::localizedRoute('blog.index', ['locale' => $locale], $query);
        }

        return self::localizedRoute('blog.show', [
            'locale' => $locale,
            'slug' => $translated->slug,
        ], $query);
    }

    private static function videoLessonUrlFor(string $locale, array $query, bool $strict = false): ?string
    {
        $slug = request()->route('slug');

        if (! is_string($slug) || $slug === '') {
            return null;
        }

        $lesson = VideoLesson::query()
            ->forLocale(app()->getLocale())
            ->published()
            ->where('slug', $slug)
            ->first();

        if (! $lesson) {
            return self::localizedRoute('videos.index', ['locale' => $locale], $query);
        }

        if ($lesson->locale === $locale) {
            return self::localizedRoute('videos.show', [
                'locale' => $locale,
                'slug' => $lesson->slug,
            ], $query);
        }

        $translated = self::translatedLesson($lesson, $locale);

        if (! $translated) {
            return $strict ? '' : self::localizedRoute('videos.index', ['locale' => $locale], $query);
        }

        return self::localizedRoute('videos.show', [
            'locale' => $locale,
            'slug' => $translated->slug,
        ], $query);
    }

    private static function translatedCategory(BlogCategory $category, string $locale): ?BlogCategory
    {
        if (is_string($category->translation_key) && $category->translation_key !== '') {
            return BlogCategory::query()
                ->forLocale($locale)
                ->active()
                ->where('translation_key', $category->translation_key)
                ->first();
        }

        return BlogCategory::query()
            ->forLocale($locale)
            ->active()
            ->where('sort_order', $category->sort_order)
            ->first();
    }

    private static function translatedPost(BlogPost $post, string $locale): ?BlogPost
    {
        if (! is_string($post->translation_key) || $post->translation_key === '') {
            return null;
        }

        return BlogPost::query()
            ->forLocale($locale)
            ->published()
            ->where('translation_key', $post->translation_key)
            ->first();
    }

    private static function translatedLesson(VideoLesson $lesson, string $locale): ?VideoLesson
    {
        if (! is_string($lesson->translation_key) || $lesson->translation_key === '') {
            return null;
        }

        return VideoLesson::query()
            ->forLocale($locale)
            ->published()
            ->where('translation_key', $lesson->translation_key)
            ->first();
    }

    public static function contentSetLocale(ContentSet $set): string
    {
        return self::contentLocaleFor((string) $set->language);
    }

    public static function contentLocaleFor(?string $language): string
    {
        $locale = self::normalize((string) $language);

        return $locale !== null && self::isEnabled($locale) ? $locale : self::siteDefaultLocale();
    }

    /** A set has one address, so these routes carry no locale choice of their own (O-309). */
    public static function isContentSetRoute(): bool
    {
        return self::isContentSetRouteOf(request());
    }

    public static function isContentSetRouteOf(Request $request): bool
    {
        return in_array($request->route()?->getName(), self::CONTENT_SET_ROUTES, true);
    }

    /** What this one request asks to be answered in, which is a client's statement and never a stored choice. */
    public static function requestOverride(Request $request): ?string
    {
        $requestLocale = self::normalize($request->headers->get('X-Locale') ?: QueryParam::nullable($request, 'locale'));

        return self::isEnabled($requestLocale) ? $requestLocale : null;
    }

    /** The language the reader has chosen and kept, or null when they never chose one. */
    public static function storedPreference(Request $request): ?string
    {
        $user = $request->user();

        foreach (['locale', 'preferred_locale'] as $key) {
            $userLocale = self::normalize(data_get($user, $key));

            if (self::isEnabled($userLocale)) {
                return $userLocale;
            }
        }

        $cookieLocale = self::normalize($request->cookie('locale'));

        return self::isEnabled($cookieLocale) ? $cookieLocale : null;
    }

    public static function recordChoice(Request $request, Response $response, string $locale): void
    {
        if ($request->cookie('locale') !== $locale) {
            $response->headers->setCookie(cookie('locale', $locale, 60 * 24 * 365));
        }
    }

    public static function readerPreference(Request $request): ?string
    {
        return self::requestOverride($request) ?? self::storedPreference($request);
    }

    public static function contentSetCanonicalUrl(): ?string
    {
        $routeName = request()->route()?->getName();
        $set = request()->route('contentSet');

        if (! in_array($routeName, self::CONTENT_SET_ROUTES, true) || ! $set instanceof ContentSet) {
            return null;
        }

        // Every game page of a set consolidates onto the set page (O-308).
        return self::localizedRoute('games.show', ['locale' => self::contentSetLocale($set), 'contentSet' => $set]);
    }

    private static function contentSetUrlFor(string $locale, array $query, bool $strict, string $routeName): ?string
    {
        $set = request()->route('contentSet');

        if (! $set instanceof ContentSet) {
            return null;
        }

        $contentLocale = self::contentSetLocale($set);

        if ($strict && $locale !== $contentLocale) {
            return '';
        }

        // The set's own language, never the requested one, or the link only answers 301 (O-309).
        return self::localizedRoute($routeName, ['locale' => $contentLocale, 'contentSet' => $set], $query);
    }

    private static function localizedRoute(string $name, array $routeParameters, array $query = []): string
    {
        foreach (array_keys($routeParameters) as $key) {
            unset($query[$key]);
        }

        return route($name, array_merge($routeParameters, $query));
    }

    private static function appendQuery(string $url, array $query): string
    {
        if ($query === []) {
            return $url;
        }

        return $url.'?'.http_build_query($query, '', '&', PHP_QUERY_RFC3986);
    }
}
