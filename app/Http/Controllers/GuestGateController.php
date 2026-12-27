<?php

namespace App\Http\Controllers;

use App\Services\Games\GuestPlayExperiment;
use App\Support\GuestBinding;
use App\Support\Localization;
use App\Support\QueryParam;
use App\Support\ReturnableGamePath;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

class GuestGateController extends Controller
{
    private const KEPT_DESTINATIONS = ['organizations.join.show', 'payments.return'];

    public function __construct(
        private readonly GuestPlayExperiment $experiment,
    ) {}

    public function google(Request $request, string $locale): RedirectResponse
    {
        if ($signedIn = $this->signedInRedirect($request)) {
            return $signedIn;
        }

        $this->remember($request, 'google');

        $response = redirect()->route('auth.google.redirect');

        if ($this->cameFromAChosenLanguage($request)) {
            Localization::recordChoice($request, $response, $locale);
        }

        return $response;
    }

    public function register(Request $request, string $locale): RedirectResponse
    {
        if ($signedIn = $this->signedInRedirect($request)) {
            return $signedIn;
        }

        $this->remember($request, 'register');

        return redirect()->to(Localization::path('/register', $locale));
    }

    public function login(Request $request, string $locale): RedirectResponse
    {
        if ($signedIn = $this->signedInRedirect($request)) {
            return $signedIn;
        }

        $this->remember($request, 'login');

        return redirect()->to(Localization::path('/login', $locale));
    }

    /**
     * @return array{path: string, route: string, parameters: array<string, mixed>}|null
     */
    private function requestedPath(Request $request): ?array
    {
        return ReturnableGamePath::match(QueryParam::string($request, 'path'), ReturnableGamePath::PAGE_ROUTES);
    }

    private function signedInRedirect(Request $request): ?RedirectResponse
    {
        $match = $request->user() !== null ? $this->requestedPath($request) : null;

        return $match !== null ? redirect()->to($match['path']) : null;
    }

    /**
     * @param  array{path: string, route: string}  $match
     */
    private function keepsStoredDestination(Request $request, array $match): bool
    {
        $stored = $request->session()->get('url.intended');

        if (! is_string($stored) || ! in_array($match['route'], ReturnableGamePath::PAGE_ROUTES, true)) {
            return false;
        }

        $route = ReturnableGamePath::match((string) parse_url($stored, PHP_URL_PATH), self::KEPT_DESTINATIONS)['route'] ?? null;

        return in_array($route, self::KEPT_DESTINATIONS, true);
    }

    private function remember(Request $request, string $destination): void
    {
        if (! $request->hasSession()) {
            return;
        }

        $match = $this->requestedPath($request);
        $sameOrigin = $this->sameOriginNavigation($request);

        // A `GET` writing the post-authentication destination is reachable cross-site, so
        // only a navigation this site started may set it; the redirect itself still runs.
        if ($match !== null && $sameOrigin && ! $this->keepsStoredDestination($request, $match)) {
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
            return ! in_array($match['route'], [...ReturnableGamePath::LIBRARY_ROUTES, ...ReturnableGamePath::PAGE_ROUTES], true);
        }

        return ! $request->has('source')
            || strtolower(trim(QueryParam::string($request, 'source'))) === 'game';
    }

    private function cameFromAChosenLanguage(Request $request): bool
    {
        $match = $this->requestedPath($request);

        return $match !== null
            && $this->sameOriginNavigation($request)
            && ! in_array($match['route'], Localization::CONTENT_SET_ROUTES, true);
    }

    private function sameOriginNavigation(Request $request): bool
    {
        $purpose = strtolower($request->headers->get('Sec-Purpose', '').' '.$request->headers->get('Purpose', ''));

        if (str_contains($purpose, 'prefetch')) {
            return false;
        }

        $site = strtolower(trim((string) $request->headers->get('Sec-Fetch-Site')));

        // A missing header is not evidence that this site initiated the
        // navigation. Fail closed so a legacy client or header-stripping proxy
        // cannot overwrite the bounded post-authentication destination.
        return $site === 'same-origin' || $site === 'none';
    }
}
