<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use App\Support\Localization;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireActiveSubscription
{
    /**
     * Content creation and editing require a live entitlement. ensure() re-opens
     * a resumable free grant's window, so this refuses only a grant ended by a
     * refund or an administrator, an organisation-seat stand-down and an account
     * with no free plan row — and fails closed for those rather than assume the
     * free tier. Reading, playing, hosting, deleting and visibility changes stay
     * open so a lapsed owner never loses access to what they already made.
     */
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if ($user instanceof User) {
            app(FreeSubscriptionService::class)->ensure($user);

            if ($user->activeSubscription()->exists()) {
                return $next($request);
            }
        }

        if ($request->expectsJson()) {
            return response()->json([
                'message' => __('billing.subscription_required'),
            ], Response::HTTP_PAYMENT_REQUIRED);
        }

        return redirect()
            ->to(Localization::path('/pricing'))
            ->with('error', __('billing.subscription_required'));
    }
}
