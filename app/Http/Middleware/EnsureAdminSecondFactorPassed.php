<?php

namespace App\Http\Middleware;

use App\Services\Auth\AdminSecondFactorSession;
use Closure;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Auth\SessionGuard;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class EnsureAdminSecondFactorPassed
{
    public function __construct(
        private readonly AdminSecondFactorSession $secondFactor,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $guard = Filament::auth();
        $user = $guard->user();
        $session = session()->driver();

        if ($user === null || ! $this->secondFactor->isRequired() || $this->secondFactor->passedFor($session, $user)) {
            return $next($request);
        }

        if ($guard instanceof SessionGuard) {
            $guard->logoutCurrentDevice();
        } else {
            $guard->logout();
        }

        $this->secondFactor->forget($session);

        Notification::make()
            ->warning()
            ->title(__('admin.users.second_factor_required'))
            ->send();

        return redirect()->to(Filament::getLoginUrl());
    }
}
