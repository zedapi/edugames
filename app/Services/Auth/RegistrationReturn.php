<?php

namespace App\Services\Auth;

use App\Models\ContentSet;
use App\Services\Games\GameContentService;
use App\Services\Games\GameProjectionService;
use App\Support\Localization;
use App\Support\ReturnableGamePath;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route as RouteFacade;

class RegistrationReturn
{
    private const SESSION_KEY = 'post_register.game_path';

    private const AUTH_PAGE_PATTERN = '#^/(?:[a-z]{2}/)?(?:login|register|forgot-password|confirm-password|auth/google)(?:/|$)#';

    public function __construct(
        private readonly GameContentService $games,
        private readonly GameProjectionService $projection,
    ) {}

    public function remember(Request $request): void
    {
        if (! $request->hasSession() || $request->user() !== null) {
            return;
        }

        $path = $this->ownRefererPath($request);

        if ($path === null) {
            return;
        }

        $match = ReturnableGamePath::match($path);

        if ($match !== null) {
            $request->session()->put(self::SESSION_KEY, $match['path']);
        } elseif (preg_match(self::AUTH_PAGE_PATTERN, $path) !== 1) {
            $request->session()->forget(self::SESSION_KEY);
        }
    }

    public function destination(Request $request, string $fallback): string
    {
        $stored = $request->session()->pull(self::SESSION_KEY);
        $match = ReturnableGamePath::match((string) $this->ownRefererPath($request))
            ?? ReturnableGamePath::match(is_string($stored) ? $stored : '');

        if ($match === null || ! $this->openToAnyone($match)) {
            return $fallback;
        }

        return Localization::appAbsoluteUrl($match['path']);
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
     * @param  array{path: string, route: string}  $match
     */
    private function openToAnyone(array $match): bool
    {
        $route = RouteFacade::getRoutes()->match(Request::create($match['path'], 'GET'));

        if (! in_array('contentSet', $route->parameterNames(), true)) {
            return true;
        }

        $set = (new ContentSet)->resolveRouteBinding($route->parameter('contentSet'));

        return $set instanceof ContentSet
            && $this->games->canView(null, $set)
            && $this->projection->canPlayAs($set, explode('.', $match['route'])[1]);
    }
}
