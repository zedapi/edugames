<?php

namespace App\Http\Controllers;

use App\Services\Games\GuestPlayExperiment;
use App\Support\GuestBinding;
use App\Support\Localization;
use App\Support\QueryParam;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Route as RouteFacade;
use Throwable;

class GuestGateController extends Controller
{
    /**
     * Where a guest may be sent back to. A path that does not resolve to one of these
     * routes is dropped rather than followed: the parameter reaches the session as the
     * post-authentication destination.
     */
    private const MAX_CANDIDATE_BYTES = 512;

    private const RETURNABLE_ROUTES = [
        'games.tug-of-war.play',
        'games.tug-of-war.demo.play',
        'games.free.show',
        'games.baraban.play',
        'games.match-pairs.play',
        'games.grouping.play',
        'games.jeopardy.play',
        'games.tickets.play',
        'games.true-false.play',
        'games.odd-one-out.play',
        // The library reader's preview boundary shows the same gate, so a guest who
        // signs in from it must land back on the page they were reading. A path not in
        // this list is dropped silently.
        'library.read',
        'library.show',
    ];

    private const LIBRARY_ROUTES = ['library.read', 'library.show'];

    public function __construct(
        private readonly GuestPlayExperiment $experiment,
    ) {}

    public function google(Request $request, string $locale): RedirectResponse
    {
        $this->remember($request, 'google');

        $response = redirect()->route('auth.google.redirect');

        if ($this->cameFromAChosenLanguage($request)) {
            Localization::recordChoice($request, $response, $locale);
        }

        return $response;
    }

    public function register(Request $request, string $locale): RedirectResponse
    {
        $this->remember($request, 'register');

        return redirect()->to(Localization::path('/register', $locale));
    }

    public function login(Request $request, string $locale): RedirectResponse
    {
        $this->remember($request, 'login');

        return redirect()->to(Localization::path('/login', $locale));
    }

    private function remember(Request $request, string $destination): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $match = $this->returnableMatch(QueryParam::string($request, 'path'));
        $sameOrigin = $this->sameOriginNavigation($request);

        // A `GET` writing the post-authentication destination is reachable cross-site, so
        // only a navigation this site started may set it; the redirect itself still runs.
        if ($match !== null && $sameOrigin) {
            $request->session()->put('url.intended', Localization::appAbsoluteUrl($match['path']));
        }

        if (! $sameOrigin || ! $this->countsAsQuotaClick($request, $match)) {
            return;
        }

        $hash = GuestBinding::existingHash($request->session());

        if ($hash === null) {
            return;
        }

        $this->experiment->record(
            $this->experiment->variantFor($hash),
            GuestPlayExperiment::COUNTER_GATE_CLICK_PREFIX.$destination,
        );
    }

    /**
     * @param  array{path: string, route: string}|null  $match
     */
    private function countsAsQuotaClick(Request $request, ?array $match): bool
    {
        if ($match !== null) {
            return ! in_array($match['route'], self::LIBRARY_ROUTES, true);
        }

        return ! $request->has('source')
            || strtolower(trim(QueryParam::string($request, 'source'))) === 'game';
    }

    private function cameFromAChosenLanguage(Request $request): bool
    {
        $match = $this->returnableMatch(QueryParam::string($request, 'path'));

        return $match !== null
            && $this->sameOriginNavigation($request)
            && ! in_array($match['route'], Localization::CONTENT_SET_ROUTES, true);
    }

    private function sameOriginNavigation(Request $request): bool
    {
        $site = strtolower(trim((string) $request->headers->get('Sec-Fetch-Site')));

        // A missing header is not evidence that this site initiated the
        // navigation. Fail closed so a legacy client or header-stripping proxy
        // cannot overwrite the bounded post-authentication destination.
        return $site === 'same-origin' || $site === 'none';
    }

    /**
     * @return array{path: string, route: string}|null
     */
    private function returnableMatch(string $candidate): ?array
    {
        $path = trim($candidate);

        if ($path === '' || strlen($path) > self::MAX_CANDIDATE_BYTES || ! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            return null;
        }

        if (preg_match('/[\\\\\x00-\x1f\x7f]/', $path) === 1 || str_contains($path, '://')) {
            return null;
        }

        // Only the matched path is remembered: a query string reaches the session otherwise.
        $path = (string) parse_url($path, PHP_URL_PATH);

        if ($path === '' || ! str_starts_with($path, '/')) {
            return null;
        }

        try {
            $route = RouteFacade::getRoutes()->match(Request::create($path, 'GET'));
        } catch (Throwable) {
            return null;
        }

        $name = (string) $route->getName();

        return in_array($name, self::RETURNABLE_ROUTES, true) ? ['path' => $path, 'route' => $name] : null;
    }
}
