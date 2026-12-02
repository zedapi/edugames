<?php

namespace App\Http\Middleware;

use App\Support\ApiResponse;
use App\Support\Localization;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class EnsureUserIsNotBanned
{
    public function handle(Request $request, Closure $next): Response
    {
        $user = $request->user();

        if (! $user?->isBanned()) {
            return $next($request);
        }

        Auth::logout();
        $request->session()->invalidate();
        $request->session()->regenerateToken();

        if ($request->expectsJson()) {
            return ApiResponse::error('account_banned', 'auth.messages.account_banned', 403);
        }

        return redirect()->to(Localization::path('/login'))
            ->withErrors(['username' => __('auth.messages.account_banned')]);
    }
}
