<?php

namespace App\Filament\Widgets\Dashboard;

use App\Filament\Widgets\Dashboard\Concerns\InteractsWithDashboardAnalytics;
use App\Support\Money;
use Filament\Widgets\Widget;

class BusinessMetricsWidget extends Widget
{
    use InteractsWithDashboardAnalytics;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = [
        'default' => 1,
        'md' => 2,
        'xl' => 1,
    ];

    protected string $view = 'filament.widgets.dashboard.business-metrics';

    protected ?string $placeholderHeight = '360px';

    public static function canView(): bool
    {
        return static::canViewFinancialMetrics() || static::canViewUserMetrics();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getRevenue(): ?array
    {
        if (! static::canViewFinancialMetrics()) {
            return null;
        }

        $actor = static::dashboardActor();

        if ($actor === null) {
            return null;
        }

        return $this->resolveMetric(function () use ($actor): array {
            $currency = $this->analytics()->canonicalCurrency($actor, null);

            return $this->analytics()->recurringRevenue($actor, $currency);
        });
    }

    /**
     * @return array{dau:int|null,mau:int,stickiness:float|null,includes_today:bool}|null
     */
    public function getEngagement(): ?array
    {
        if (! static::canViewUserMetrics()) {
            return null;
        }

        $actor = static::dashboardActor();

        if ($actor === null) {
            return null;
        }

        return $this->resolveMetric(fn (): array => $this->analytics()->engagement($actor));
    }

    public function getActiveGuests(): ?int
    {
        if (! static::canViewUserMetrics()) {
            return null;
        }

        $actor = static::dashboardActor();

        if ($actor === null) {
            return null;
        }

        try {
            return $this->analytics()->activeGuestsToday($actor);
        } catch (\Throwable $exception) {
            report($exception);

            return null;
        }
    }

    public function formatMoney(int $minor, string $currency): string
    {
        return Money::nonBreaking(Money::format($minor, $currency));
    }

    public function formatCount(int $value): string
    {
        return number_format($value, 0, '.', ' ');
    }
}
