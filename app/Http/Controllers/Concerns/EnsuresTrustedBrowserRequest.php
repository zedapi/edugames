<?php

namespace App\Http\Controllers\Concerns;

use Illuminate\Http\Request;

trait EnsuresTrustedBrowserRequest
{
    private function ensureTrustedBrowserRequest(Request $request): void
    {
        $host = strtolower((string) $request->getHost());
        $origin = (string) $request->headers->get('Origin', '');
        $referer = (string) $request->headers->get('Referer', '');

        if ($origin !== '') {
            $originHost = strtolower((string) parse_url($origin, PHP_URL_HOST));

            if ($originHost === '' || $originHost !== $host) {
                abort(response()->json(['ok' => false, 'error' => 'Invalid origin'], 403));
            }
        } elseif ($referer !== '') {
            $refererHost = strtolower((string) parse_url($referer, PHP_URL_HOST));

            if ($refererHost === '' || $refererHost !== $host) {
                abort(response()->json(['ok' => false, 'error' => 'Invalid origin'], 403));
            }
        }

        $userAgent = trim((string) ($request->userAgent() ?: ''));
        $xhr = strtolower((string) $request->headers->get('X-Requested-With', ''));
        $fetchSite = strtolower((string) $request->headers->get('Sec-Fetch-Site', ''));

        if ($userAgent === '' || ($xhr !== 'xmlhttprequest' && $fetchSite === '')) {
            abort(response()->json(['ok' => false, 'error' => 'Browser required'], 403));
        }

        if ($fetchSite !== '' && ! in_array($fetchSite, ['same-origin', 'same-site', 'none'], true)) {
            abort(response()->json(['ok' => false, 'error' => 'Invalid fetch metadata'], 403));
        }
    }
}
