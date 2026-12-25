<?php

namespace App\Http\Middleware;

use App\Services\Auth\AdminImpersonationService;
use App\Services\Auth\DeviceSessionService;
use App\Support\ApiResponse;
use App\Support\Localization;
use Closure;
use Filament\Facades\Filament;
use Filament\Notifications\Notification;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use Symfony\Component\HttpFoundation\Response;

class SyncAuthenticatedDevice
{
    public function __construct(
        private readonly DeviceSessionService $devices,
        private readonly AdminImpersonationService $impersonation,
    ) {}

    public function handle(Request $request, Closure $next): Response
    {
        $isAdminRoute = $this->isAdminPanelRoute($request);

        // A new handoff replaces the session it lands in, so an ended one must not refuse it.
        if (! $isAdminRoute && ! $request->routeIs('impersonation.enter')) {
            $redirectUrl = $this->impersonation->endWithoutAuthority($request);

            if ($redirectUrl !== null) {
                return $this->endedSessionResponse($request, $redirectUrl);
            }
        }

        if (Auth::check()) {
            $user = Auth::user();

            // Sessions are matched by exact session id: revocation deletes the
            // database session row, so a browser-fingerprint match would only
            // ever hit a *different* session and lock a fresh login out of the
            // account it just opened. The fingerprint clause stays on for
            // non-database drivers, where the row cannot be deleted.
            if ($this->devices->isCurrentSessionRevoked($request, $user, exactSessionOnly: true)) {
                $redirectUrl = $isAdminRoute
                    ? Filament::getPanel(config('admin.panel.id'))->getLoginUrl()
                    : Localization::path('/login', Localization::detect($request));

                Auth::logout();
                $request->session()->invalidate();
                $request->session()->regenerateToken();

                if ($isAdminRoute && ! $request->expectsJson()) {
                    Notification::make()
                        ->danger()
                        ->title(__('profile.device_revoked'))
                        ->send();

                    return redirect()->to($redirectUrl);
                }

                return $this->endedSessionResponse($request, $redirectUrl);
            }

            $this->devices->syncCurrentSession($request, $user);
        }

        return $next($request);
    }

    private function endedSessionResponse(Request $request, string $redirectUrl): Response
    {
        if ($request->expectsJson()) {
            return ApiResponse::error(
                'session_revoked',
                'profile.device_revoked',
                401,
                data: [
                    'redirect' => $redirectUrl,
                ],
            );
        }

        return redirect()
            ->to($redirectUrl)
            ->with('status', __('profile.device_revoked'));
    }

    private function isAdminPanelRoute(Request $request): bool
    {
        $routeName = (string) ($request->route()?->getName() ?? '');

        return $routeName !== ''
            && str_starts_with($routeName, 'filament.'.config('admin.panel.id').'.');
    }
}
