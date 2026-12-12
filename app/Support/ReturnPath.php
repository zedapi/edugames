<?php

namespace App\Support;

use Illuminate\Http\Request;

class ReturnPath
{
    // A GET that writes the post-authentication destination is reachable cross-site, so only a
    // navigation this site started may set it; a missing header fails closed (SEC-18).
    public static function sameOriginNavigation(Request $request): bool
    {
        $site = strtolower(trim((string) $request->headers->get('Sec-Fetch-Site')));

        return $site === 'same-origin' || $site === 'none';
    }

    public static function remember(Request $request, string $url): void
    {
        if (! $request->hasSession() || ! self::sameOriginNavigation($request)) {
            return;
        }

        $request->session()->put('url.intended', $url);
    }
}
