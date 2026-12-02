<?php

namespace App\Filament\Widgets\Dashboard\Concerns;

use App\Models\User;
use App\Services\Admin\AdminDashboardAnalyticsService;
use Illuminate\Support\Facades\Auth;
use Throwable;

/**
 * Shared fail-closed authorization and error handling for dashboard widgets.
 *
 * admin.access grants panel entry only. Every widget must additionally prove a
 * domain permission before any query or cache read happens.
 */
trait InteractsWithDashboardAnalytics
{
    public bool $hasAnalyticsError = false;

    protected static function dashboardActor(): ?User
    {
        $actor = Auth::guard('admin')->user();

        if ($actor instanceof User) {
            return $actor;
        }

        $actor = Auth::user();

        return $actor instanceof User ? $actor : null;
    }

    protected static function actorCan(string ...$permissions): bool
    {
        $actor = static::dashboardActor();

        if (! $actor instanceof User) {
            return false;
        }

        foreach ($permissions as $permission) {
            if ($actor->hasAdminPermission((string) config('admin.permissions.'.$permission))) {
                return true;
            }
        }

        return false;
    }

    protected static function canViewUserMetrics(): bool
    {
        return static::actorCan('users_view');
    }

    protected static function canViewFinancialMetrics(): bool
    {
        return static::actorCan('payments_view', 'payments_manage');
    }

    protected static function canViewSubscriptionMetrics(): bool
    {
        return static::actorCan('payments_view', 'subscriptions_manage');
    }

    /**
     * Matches the established content gate in
     * App\Filament\Resources\Users\Pages\ViewUser::canViewContent().
     */
    protected static function canViewContentMetrics(): bool
    {
        return static::actorCan('content_moderate', 'content_manage', 'games_manage', 'library_manage');
    }

    protected function analytics(): AdminDashboardAnalyticsService
    {
        return app(AdminDashboardAnalyticsService::class);
    }

    /**
     * Resolve a metric, converting a failure into an explicit error state.
     *
     * A failed aggregate must never be rendered as zero: that would read as
     * "no business activity" rather than "the number is unavailable".
     */
    protected function resolveMetric(callable $callback): mixed
    {
        try {
            return $callback();
        } catch (Throwable $exception) {
            report($exception);
            $this->hasAnalyticsError = true;

            return null;
        }
    }

    public function retryAnalytics(): void
    {
        $this->hasAnalyticsError = false;
    }
}
