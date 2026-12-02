<?php

namespace App\Http\Middleware;

use App\Support\Localization;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\URL;
use Symfony\Component\HttpFoundation\Response;

class SetLocale
{
    public function handle(Request $request, Closure $next): Response
    {
        $isAdminRequest = Localization::isAdminRequest($request);
        $locale = $isAdminRequest
            ? Localization::detectAdmin($request)
            : Localization::detect($request);

        App::setLocale($locale);
        URL::defaults(['locale' => $locale]);

        $response = $next($request);
        $responseLocale = Localization::isEnabled(app()->getLocale()) ? app()->getLocale() : $locale;

        $response->headers->set('Content-Language', $responseLocale);

        // On a set route the rendered language follows the reader, not the address, so a shared
        // cache may not key this response on its URL alone (O-307's condition, SEC-05, SEO-02).
        if (Localization::isContentSetRouteOf($request)) {
            $response->setVary('Cookie', false);
        }

        if (! $isAdminRequest
            && $this->mayRecordTheChoice($request, $response, $responseLocale)
            && $request->cookie('locale') !== $responseLocale) {
            $response->headers->setCookie(cookie('locale', $responseLocale, 60 * 24 * 365));
        }

        return $response;
    }

    /**
     * Only an address the reader navigated to is a language choice. A set's address names the set's
     * language (O-310), a per-request override is a statement about one response and never a stored
     * choice, and a sub-resource, an XHR, a redirect or a JSON answer is not a navigation at all.
     * The two locale endpoints write the cookie themselves; this records nothing for them.
     */
    private function mayRecordTheChoice(Request $request, Response $response, string $responseLocale): bool
    {
        if (! $this->isNavigation($request, $response)) {
            return false;
        }

        if (Localization::storedPreference($request) === $responseLocale) {
            return true;
        }

        return ! Localization::isContentSetRouteOf($request)
            && Localization::normalize($request->route('locale')) === $responseLocale;
    }

    private function isNavigation(Request $request, Response $response): bool
    {
        if ($response->isRedirection()
            || ! str_contains((string) $response->headers->get('Content-Type'), 'text/html')) {
            return false;
        }

        $destination = (string) $request->headers->get('Sec-Fetch-Dest');

        return $destination === '' || $destination === 'document';
    }
}
