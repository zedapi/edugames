<?php

namespace App\Filament\Widgets\Dashboard;

use App\Filament\Widgets\Dashboard\Concerns\InteractsWithDashboardAnalytics;
use App\Filament\Widgets\Dashboard\Concerns\LabelsCountries;
use App\Services\Admin\AdminDashboardAnalyticsService;
use Filament\Widgets\Widget;

class RegisteredCountriesWidget extends Widget
{
    use InteractsWithDashboardAnalytics;
    use LabelsCountries;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = [
        'default' => 1,
        'md' => 1,
        'xl' => 1,
    ];

    protected string $view = 'filament.widgets.dashboard.registered-countries';

    public string $range = 'all';

    public static function canView(): bool
    {
        return static::canViewUserMetrics();
    }

    /**
     * @return array<int, array{key:string,label:string}>
     */
    public function getRangeOptions(): array
    {
        return array_map(
            fn (string $range): array => [
                'key' => $range,
                'label' => __('admin.dashboard.registered_countries.ranges.'.$range),
            ],
            AdminDashboardAnalyticsService::REGISTRATION_COUNTRY_RANGES,
        );
    }

    public function setRange(string $range): void
    {
        abort_unless(static::canView(), 403);

        $this->range = $this->analytics()->canonicalRegistrationCountryRange($range);
    }

    /**
     * @return array{range:string,rows:list<array{code:string,count:int}>,others:int,unknown:int,total:int,countries:int}|null
     */
    public function getStats(): ?array
    {
        $actor = static::dashboardActor();

        if ($actor === null) {
            return null;
        }

        return $this->resolveMetric(function () use ($actor): array {
            $this->range = $this->analytics()->canonicalRegistrationCountryRange($this->range);

            return $this->analytics()->registeredUsersByCountry($actor, $this->range);
        });
    }

    public function share(int $count, int $total): float
    {
        return $total > 0 ? round($count / $total * 100, 1) : 0.0;
    }

    public function formatCount(int $value): string
    {
        return number_format($value, 0, '.', ' ');
    }

    public function formatShare(int $count, int $total): string
    {
        return number_format($this->share($count, $total), 1, '.', ' ').'%';
    }
}
