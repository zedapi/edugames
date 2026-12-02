<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ValidateSupportRequestHeaders
{
    private const MAX_USER_AGENT_BYTES = 512;

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        $userAgent = (string) $request->headers->get('User-Agent', '');

        if ($userAgent !== '' && $this->hasUnsafeHeaderValue($userAgent, self::MAX_USER_AGENT_BYTES)) {
            abort(400, __('support.errors.invalid_request_headers'));
        }

        return $next($request);
    }

    private function hasUnsafeHeaderValue(string $value, int $maxBytes): bool
    {
        return strlen($value) > $maxBytes
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1;
    }
}
