<?php

namespace App\Support;

use Illuminate\Routing\Route;

final class CredentialPages
{
    /**
     * A single-use credential in the URL is also in the DOM of the page it opens, so no
     * third-party script runs there.
     */
    private const CREDENTIAL_PARAMETERS = ['token', 'signature', 'code', 'hash', 'email', 'watch'];

    /**
     * The code-based reset and verify screens type or print a credential without carrying one in
     * the request, so the parameter list alone does not reach them.
     */
    private const CREDENTIAL_ROUTES = [
        'account.restore',
        'forgot-password',
        'forgot-password.*',
        'password.confirm',
        'register.verify',
    ];

    public static function requestCarriesCredential(): bool
    {
        $request = request();
        $route = $request->route();

        if ($request->routeIs(...self::CREDENTIAL_ROUTES)) {
            return true;
        }

        foreach (self::CREDENTIAL_PARAMETERS as $parameter) {
            if ($request->query->has($parameter)) {
                return true;
            }

            if ($route instanceof Route && $route->hasParameter($parameter)) {
                return true;
            }
        }

        return false;
    }
}
