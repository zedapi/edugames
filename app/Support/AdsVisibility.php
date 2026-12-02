<?php

namespace App\Support;

use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Auth;

final class AdsVisibility
{
    /**
     * A single-use credential in the URL is also in the DOM of the page it opens, so no
     * third-party script runs there.
     */
    private const CREDENTIAL_PARAMETERS = ['token', 'signature', 'code', 'hash', 'email'];

    /**
     * The code-based reset and verify screens type or print a credential without carrying one in
     * the request, so the parameter list alone does not reach them.
     */
    private const CREDENTIAL_ROUTES = [
        'forgot-password',
        'forgot-password.*',
        'password.confirm',
        'register.verify',
    ];

    public static function configuredClientId(): string
    {
        if (! (bool) config('edugames.ads.adsense.enabled', false)) {
            return '';
        }

        $clientId = trim((string) config('edugames.ads.adsense.client_id', ''));

        return preg_match('/^ca-pub-[0-9]{10,20}$/', $clientId) === 1 ? $clientId : '';
    }

    public static function adsenseClientId(): string
    {
        $clientId = self::configuredClientId();

        if ($clientId === '') {
            return '';
        }

        if (self::requestCarriesCredential()) {
            return '';
        }

        return self::viewerHoldsPaidAccess() ? '' : $clientId;
    }

    private static function viewerHoldsPaidAccess(): bool
    {
        $user = Auth::user();

        if (! $user instanceof User) {
            return false;
        }

        $subscription = $user->loadMissing('activeSubscription.plan')->activeSubscription;

        if ($subscription === null) {
            return false;
        }

        $planCode = trim((string) $subscription->plan?->code);

        return $planCode !== '' && $planCode !== FreeSubscriptionService::PLAN_CODE;
    }

    /**
     * Public because the rule is about third-party script, not about ads: the analytics
     * loader reads the same answer, and one credential page must not have two tests.
     */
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
