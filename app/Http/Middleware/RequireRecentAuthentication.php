<?php

namespace App\Http\Middleware;

use App\Models\User;
use App\Support\ApiResponse;
use App\Support\Localization;
use App\Support\RecentAuthentication;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class RequireRecentAuthentication
{
    /**
     * @param  Closure(Request): Response  $next
     */
    public function handle(Request $request, Closure $next): Response
    {
        if (RecentAuthentication::isRecent($request)) {
            return $next($request);
        }

        $user = $request->user();
        $canConfirmWithPassword = RecentAuthentication::canConfirmWithPassword($user);
        $confirmUrl = $this->confirmUrl($request, $user, $canConfirmWithPassword);
        $messageKey = match (true) {
            $canConfirmWithPassword => 'auth.messages.recent_auth_required',
            $confirmUrl !== null => 'auth.messages.recent_auth_google_required',
            default => 'auth.messages.recent_auth_sign_in_again',
        };

        if ($request->expectsJson()) {
            return ApiResponse::error(
                'recent_auth_required',
                $messageKey,
                403,
                data: [
                    'confirm_url' => $confirmUrl,
                    'password_confirmation_available' => $canConfirmWithPassword,
                ],
            );
        }

        if ($confirmUrl === null) {
            return back()->withErrors(['recent_auth' => __($messageKey)]);
        }

        $request->session()->put('url.intended', $request->fullUrl());

        return redirect()->to($confirmUrl);
    }

    /**
     * Password-less Google accounts cannot satisfy a password challenge, so they
     * re-prove ownership through the provider that holds their credential.
     */
    private function confirmUrl(Request $request, ?User $user, bool $canConfirmWithPassword): ?string
    {
        $locale = Localization::detect($request);

        if ($canConfirmWithPassword) {
            return Localization::path('/confirm-password', $locale);
        }

        if (! $user instanceof User || ! $user->socialAccounts()->where('provider', 'google')->exists()) {
            return null;
        }

        return route('auth.google.redirect', [
            'action' => 'reauth',
            'return' => Localization::path('/profile', $locale).'#sessions',
        ]);
    }
}
