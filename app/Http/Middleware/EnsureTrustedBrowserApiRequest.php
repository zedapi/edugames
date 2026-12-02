<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use Closure;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureTrustedBrowserApiRequest
{
    private const BODY_POLICIES = [
        'json' => ['application/json', 'json_body_required'],
        'multipart' => ['multipart/form-data', 'multipart_body_required'],
    ];

    public function handle(Request $request, Closure $next, string $bodyPolicy = 'json'): Response
    {
        if ($response = $this->rejectIfInvalid($request, $bodyPolicy)) {
            return $response;
        }

        /** @var Response $response */
        $response = $next($request);

        $response->headers->set('Cache-Control', 'private, no-store, max-age=0');

        return $response;
    }

    /**
     * The same browser-context signals this middleware refuses on, as a side-effect-free
     * predicate. A caller that only rates a request differently must never refuse it.
     */
    public static function hasTrustedBrowserContext(Request $request): bool
    {
        return self::hasBrowserRequestHeaders($request)
            && self::acceptsJson($request)
            && self::hasSameSiteFetchMetadata($request)
            && self::hasSameOriginReference($request)
            && self::hasOriginOnWrite($request);
    }

    private function rejectIfInvalid(Request $request, string $bodyPolicy): ?JsonResponse
    {
        [$requiredContentType, $bodyErrorCode] = self::BODY_POLICIES[$bodyPolicy] ?? self::BODY_POLICIES['json'];

        if (! self::hasBrowserRequestHeaders($request)) {
            return $this->error('browser_context_required', 403);
        }

        if (! self::acceptsJson($request)) {
            return $this->error('json_accept_required', 406);
        }

        $method = strtoupper((string) $request->getMethod());
        $contentType = strtolower((string) $request->headers->get('Content-Type', ''));

        if (in_array($method, ['POST', 'PUT', 'PATCH'], true) && ! str_contains($contentType, $requiredContentType)) {
            return $this->error($bodyErrorCode, 415);
        }

        if (! self::hasSameSiteFetchMetadata($request)) {
            return $this->error('invalid_fetch_metadata', 403);
        }

        if (! self::hasSameOriginReference($request)) {
            return $this->error('invalid_origin', 403);
        }

        return null;
    }

    /**
     * A browser always sends `Origin` on a write, so on a write an absent one is not a
     * browser. Rating only: the middleware itself still refuses on the checks above.
     */
    private static function hasOriginOnWrite(Request $request): bool
    {
        if (! in_array(strtoupper((string) $request->getMethod()), ['POST', 'PUT', 'PATCH'], true)) {
            return true;
        }

        $origin = (string) $request->headers->get('Origin', '');

        return $origin !== ''
            && strtolower((string) parse_url($origin, PHP_URL_HOST)) === strtolower((string) $request->getHost());
    }

    private static function hasBrowserRequestHeaders(Request $request): bool
    {
        $userAgent = trim((string) ($request->userAgent() ?: ''));
        $xhr = strtolower((string) $request->headers->get('X-Requested-With', ''));

        return $userAgent !== '' && $xhr === 'xmlhttprequest';
    }

    private static function acceptsJson(Request $request): bool
    {
        $accept = strtolower((string) $request->headers->get('Accept', ''));

        return $accept === '' || str_contains($accept, 'application/json');
    }

    private static function hasSameSiteFetchMetadata(Request $request): bool
    {
        $fetchSite = strtolower((string) $request->headers->get('Sec-Fetch-Site', ''));

        return $fetchSite === '' || in_array($fetchSite, ['same-origin', 'same-site', 'none'], true);
    }

    private static function hasSameOriginReference(Request $request): bool
    {
        $origin = (string) $request->headers->get('Origin', '');
        $referer = (string) $request->headers->get('Referer', '');
        $reference = $origin !== '' ? $origin : $referer;

        if ($reference === '') {
            return true;
        }

        $referenceHost = strtolower((string) parse_url($reference, PHP_URL_HOST));

        return $referenceHost !== '' && $referenceHost === strtolower((string) $request->getHost());
    }

    private function error(string $code, int $status): JsonResponse
    {
        return ApiResponse::error($code, 'auth.messages.request_rejected', $status, headers: [
            'Cache-Control' => 'private, no-store, max-age=0',
        ]);
    }
}
