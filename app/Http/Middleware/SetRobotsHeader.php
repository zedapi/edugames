<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class SetRobotsHeader
{
    public function handle(Request $request, Closure $next): Response
    {
        $response = $next($request);
        $routeName = $request->route()?->getName();
        $noindexRoutes = config('edugames.seo.noindex_routes', []);
        $isAdminRoute = is_string($routeName) && str_starts_with($routeName, 'filament.'.config('admin.panel.id').'.');

        if (! config('edugames.seo.index', false) || $isAdminRoute || $response->getStatusCode() >= 400 || in_array($routeName, $noindexRoutes, true)) {
            $response->headers->set('X-Robots-Tag', 'noindex, nofollow, noarchive');
        }

        return $response;
    }
}
