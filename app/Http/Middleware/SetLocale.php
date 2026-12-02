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

        if (! $isAdminRequest && $request->cookie('locale') !== $responseLocale) {
            $response->headers->setCookie(cookie('locale', $responseLocale, 60 * 24 * 365));
        }

        return $response;
    }
}
