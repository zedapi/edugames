<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RestrictAdminDomain
{
    private const PANEL_MEDIA_ROUTES = ['media.images.show', 'admin.users.avatar', 'support.attachments.show'];

    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (! self::isPanelHost($request)) {
            return $next($request);
        }

        // The panel is Livewire-driven and Livewire's shared endpoints are registered in
        // this group, so refusing them here would take the panel down with the public site.
        $name = (string) $request->route()?->getName();

        if ($name !== '' && preg_match('/(?:^|-)livewire\./', $name) === 1) {
            return $next($request);
        }

        if (in_array($name, self::PANEL_MEDIA_ROUTES, true)) {
            return $next($request);
        }

        abort(404);
    }

    public static function isPanelHost(Request $request): bool
    {
        $domain = trim((string) config('admin.panel.domain'));

        if ($domain === '') {
            return false;
        }

        $host = strtolower((string) (parse_url($domain, PHP_URL_HOST) ?: $domain));

        return strtolower($request->getHost()) === $host;
    }
}
