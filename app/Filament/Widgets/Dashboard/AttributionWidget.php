<?php

namespace App\Filament\Widgets\Dashboard;

use App\Filament\Widgets\Dashboard\Concerns\InteractsWithDashboardAnalytics;
use App\Services\Admin\AdminDashboardAnalyticsService;
use App\Support\Money;
use Filament\Widgets\Widget;

class AttributionWidget extends Widget
{
    use InteractsWithDashboardAnalytics;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = [
        'default' => 1,
        'md' => 'full',
    ];

    protected string $view = 'filament.widgets.dashboard.attribution';

    protected ?string $placeholderHeight = '420px';

    public string $range = '30d';

    public string $model = 'last';

    public static function canView(): bool
    {
        return static::canViewUserMetrics();
    }

    public function canSeeRevenue(): bool
    {
        return static::canViewFinancialMetrics();
    }

    /**
     * @return array<int, array{key:string,label:string}>
     */
    public function getRangeOptions(): array
    {
        return array_map(
            fn (string $range): array => ['key' => $range, 'label' => __('admin.dashboard.attribution.ranges.'.$range)],
            AdminDashboardAnalyticsService::REGISTRATION_COUNTRY_RANGES,
        );
    }

    /**
     * @return array<int, array{key:string,label:string}>
     */
    public function getModelOptions(): array
    {
        return array_map(
            fn (string $model): array => ['key' => $model, 'label' => __('admin.dashboard.attribution.models.'.$model)],
            AdminDashboardAnalyticsService::ATTRIBUTION_MODELS,
        );
    }

    public function setRange(string $range): void
    {
        abort_unless(static::canView(), 403);

        $this->range = $this->analytics()->canonicalRegistrationCountryRange($range);
    }

    public function setModel(string $model): void
    {
        abort_unless(static::canView(), 403);

        $this->model = $this->analytics()->canonicalAttributionModel($model);
    }

    /**
     * @return array{range:string,model:string,currency:string,rows:list<array{source:string,medium:string,campaign:?string,registrations:int,paying:int,revenue_minor:int}>,others:array{registrations:int,paying:int,revenue_minor:int},total:int,groups:int}|null
     */
    public function getStats(): ?array
    {
        $actor = static::dashboardActor();

        if ($actor === null) {
            return null;
        }

        return $this->resolveMetric(function () use ($actor): array {
            $this->range = $this->analytics()->canonicalRegistrationCountryRange($this->range);
            $this->model = $this->analytics()->canonicalAttributionModel($this->model);

            $stats = $this->analytics()->attributionBreakdown(
                $actor,
                $this->model,
                $this->range,
                $this->analytics()->canonicalCurrency($actor, null),
            );

            if ($this->canSeeRevenue()) {
                return $stats;
            }

            // An actor who may read accounts but not money never receives the figures, not
            // even in a payload the view would skip.
            $stats['rows'] = array_map(static function (array $row): array {
                $row['revenue_minor'] = 0;

                return $row;
            }, $stats['rows']);
            $stats['others']['revenue_minor'] = 0;

            return $stats;
        });
    }

    public function formatCount(int $value): string
    {
        return number_format($value, 0, '.', ' ');
    }

    public function formatMoney(int $minor, string $currency): string
    {
        return Money::nonBreaking(Money::format($minor, $currency));
    }

    public function formatConversion(int $paying, int $registrations): string
    {
        $share = $registrations > 0 ? round($paying / $registrations * 100, 1) : 0.0;

        return number_format($share, 1, '.', ' ').'%';
    }

    public function share(int $count, int $total): float
    {
        return $total > 0 ? round($count / $total * 100, 1) : 0.0;
    }
}
