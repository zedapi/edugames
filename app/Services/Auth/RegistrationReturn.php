<?php

namespace App\Services\Auth;

use App\Models\ContentSet;
use App\Models\LibraryBook;
use App\Services\Games\GameContentService;
use App\Services\Games\GameProjectionService;
use App\Services\Lessons\LessonCatalog;
use App\Services\Library\LibraryAccessService;
use App\Support\LibrarySupport;
use App\Support\Localization;
use App\Support\ReturnableGamePath;
use Illuminate\Http\Request;
use Throwable;

class RegistrationReturn
{
    private const SESSION_KEY = 'post_register.game_path';

    private const AUTH_PAGE_PATTERN = '#^/(?:[a-z]{2}/)?(?:login|register|forgot-password|confirm-password|auth/google)(?:/|$)#';

    private const SET_PAGE_ROUTE = 'games.show';

    private const LESSON_ROUTE = 'lessons.present';

    private const DEMO_ROUTE = 'games.tug-of-war.demo.play';

    private const FREE_GAME_ROUTE = 'games.free.show';

    private const GAME_BY_PLAY_ROUTE = [
        'games.tug-of-war.play' => GameContentService::GAME_TUG_OF_WAR,
        'games.baraban.play' => GameContentService::GAME_BARABAN,
        'games.match-pairs.play' => GameContentService::GAME_MATCH_PAIRS,
        'games.grouping.play' => GameContentService::GAME_GROUPING,
        'games.jeopardy.play' => GameContentService::GAME_JEOPARDY,
        'games.tickets.play' => GameContentService::GAME_TICKETS,
        'games.true-false.play' => GameContentService::GAME_TRUE_FALSE,
        'games.odd-one-out.play' => GameContentService::GAME_ODD_ONE_OUT,
    ];

    public function __construct(
        private readonly GameContentService $games,
        private readonly GameProjectionService $projection,
        private readonly LibraryAccessService $library,
        private readonly LessonCatalog $lessons,
    ) {}

    public function remember(Request $request): void
    {
        if (! $request->hasSession() || $request->user() !== null) {
            return;
        }

        $path = $this->carriedPath($request, $request->session()->get(self::SESSION_KEY));

        if ($path === null) {
            $request->session()->forget(self::SESSION_KEY);
        } else {
            $request->session()->put(self::SESSION_KEY, $path);
        }
    }

    public function destination(Request $request, string $fallback, ?string $locale): string
    {
        $stored = $request->session()->pull(self::SESSION_KEY);

        if ($request->session()->has('url.intended')) {
            return $fallback;
        }

        try {
            $match = $this->returnable((string) $this->carriedPath($request, $stored));

            if ($match !== null && ! in_array($match['route'], [...Localization::CONTENT_SET_ROUTES, self::LESSON_ROUTE], true)) {
                $match = $this->returnable(Localization::path($match['path'], $locale));
            }

            if ($match === null || ! $this->openToAnyone($match)) {
                return $fallback;
            }

            return Localization::appAbsoluteUrl($match['path']);
        } catch (Throwable $exception) {
            report($exception);

            return $fallback;
        }
    }

    private function carriedPath(Request $request, mixed $stored): ?string
    {
        $stored = is_string($stored) ? $stored : null;
        $referer = $this->ownRefererPath($request);

        if ($referer === null || preg_match(self::AUTH_PAGE_PATTERN, $referer) === 1) {
            return $stored;
        }

        return $this->returnable($referer)['path'] ?? null;
    }

    /**
     * @return array{path: string, route: string, parameters: array<string, mixed>}|null
     */
    private function returnable(string $path): ?array
    {
        return ReturnableGamePath::match($path, [self::SET_PAGE_ROUTE, self::LESSON_ROUTE]);
    }

    private function ownRefererPath(Request $request): ?string
    {
        $parts = parse_url((string) $request->headers->get('Referer'));

        if (! is_array($parts) || strcasecmp((string) ($parts['host'] ?? ''), $request->getHost()) !== 0) {
            return null;
        }

        return $parts['path'] ?? '/';
    }

    /**
     * @param  array{path: string, route: string, parameters: array<string, mixed>}  $match
     */
    private function openToAnyone(array $match): bool
    {
        $parameters = $match['parameters'];

        if (in_array($match['route'], ReturnableGamePath::LIBRARY_ROUTES, true)) {
            return $this->bookOpenToAnyone($match['route'], (string) ($parameters['slug'] ?? ''));
        }

        if ($match['route'] === self::LESSON_ROUTE) {
            return $this->lessons->published((string) ($parameters['locale'] ?? ''), (string) ($parameters['slug'] ?? '')) !== null;
        }

        if ($match['route'] === self::DEMO_ROUTE) {
            return $this->games->tugOfWarDemo((string) ($parameters['slug'] ?? ''), (string) ($parameters['locale'] ?? '')) !== null;
        }

        if (! array_key_exists('contentSet', $parameters)) {
            return $match['route'] === self::FREE_GAME_ROUTE;
        }

        $set = (new ContentSet)->resolveRouteBinding($parameters['contentSet']);

        if (! $set instanceof ContentSet || ! $this->games->canView(null, $set)) {
            return false;
        }

        if ($match['route'] === self::SET_PAGE_ROUTE) {
            return true;
        }

        $game = self::GAME_BY_PLAY_ROUTE[$match['route']] ?? null;

        return $game !== null && $this->projection->canPlayAs($set, $game);
    }

    private function bookOpenToAnyone(string $route, string $slug): bool
    {
        if (! LibrarySupport::isEnabled()) {
            return false;
        }

        $books = LibraryBook::query()->where('active_slug', $slug);

        if ($route === 'library.show') {
            return $books->published()->exists();
        }

        $book = $books->first();

        return $this->library->previewPages(null, $book) !== null;
    }
}
