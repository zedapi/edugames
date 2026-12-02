<?php

namespace App\Http\Middleware;

use App\Services\Auth\RememberCookieLifetime;
use Closure;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnforceRememberCookieLifetime
{
    public function __construct(
        private readonly RememberCookieLifetime $rememberCookies,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        foreach ((array) config('auth.guards', []) as $name => $settings) {
            if (! is_array($settings) || ($settings['driver'] ?? null) !== 'session') {
                continue;
            }

            $guard = Auth::guard((string) $name);

            if ($guard instanceof SessionGuard) {
                $this->rememberCookies->rejectInvalid($request, $guard);
            }
        }

        return $next($request);
    }
}
