<?php

namespace App\Filament\Pages;

use App\Filament\Widgets\Dashboard\AttributionWidget;
use App\Filament\Widgets\Dashboard\BusinessMetricsWidget;
use App\Filament\Widgets\Dashboard\ContentBreakdownWidget;
use App\Filament\Widgets\Dashboard\CountryActivityWidget;
use App\Filament\Widgets\Dashboard\DailyTrafficWidget;
use App\Filament\Widgets\Dashboard\DashboardKpiWidget;
use App\Filament\Widgets\Dashboard\FreeGameStatsWidget;
use App\Filament\Widgets\Dashboard\FunnelWidget;
use App\Filament\Widgets\Dashboard\GuestExperimentWidget;
use App\Filament\Widgets\Dashboard\PaymentDynamicsWidget;
use App\Filament\Widgets\Dashboard\PlanBreakdownWidget;
use App\Filament\Widgets\Dashboard\QueuesWidget;
use App\Filament\Widgets\Dashboard\RegisteredCountriesWidget;
use App\Filament\Widgets\Dashboard\RegistrationsWidget;
use App\Filament\Widgets\Dashboard\SubscriptionStatusWidget;
use Filament\Pages\Dashboard as BaseDashboard;
use Illuminate\Contracts\Support\Htmlable;

class Dashboard extends BaseDashboard
{
    /**
     * Scopes every dashboard-only style to this page so no other Filament
     * resource inherits the dashboard canvas or card treatment.
     *
     * @var array<string, string>
     */
    protected array $extraBodyAttributes = [
        'class' => 'admin-dashboard-page',
    ];

    public function getTitle(): string|Htmlable
    {
        return __('admin.dashboard.title');
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.dashboard.title');
    }

    public function getHeading(): string|Htmlable
    {
        return __('admin.dashboard.title');
    }

    public function getSubheading(): string|Htmlable|null
    {
        return __('admin.dashboard.subtitle');
    }

    /**
     * Explicit registration. The panel discovers widgets from
     * app/Filament/Widgets, so returning Filament::getWidgets() here would
     * render each dashboard widget twice.
     *
     * @return array<int, class-string>
     */
    public function getWidgets(): array
    {
        return [
            DashboardKpiWidget::class,
            QueuesWidget::class,
            RegistrationsWidget::class,
            AttributionWidget::class,
            PaymentDynamicsWidget::class,
            FreeGameStatsWidget::class,
            GuestExperimentWidget::class,
            ContentBreakdownWidget::class,
            FunnelWidget::class,
            SubscriptionStatusWidget::class,
            PlanBreakdownWidget::class,
            BusinessMetricsWidget::class,
            RegisteredCountriesWidget::class,
            CountryActivityWidget::class,
            DailyTrafficWidget::class,
        ];
    }

    /**
     * @return int|array<string, int|null>
     */
    public function getColumns(): int|array
    {
        return [
            'default' => 1,
            'md' => 2,
            'xl' => 2,
        ];
    }
}
