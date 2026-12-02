<?php

namespace App\Filament\Widgets\Dashboard;

use App\Filament\Widgets\Dashboard\Concerns\InteractsWithDashboardAnalytics;
use App\Filament\Widgets\Dashboard\Concerns\LabelsCountries;
use App\Services\Admin\AdminDashboardAnalyticsService;
use Carbon\CarbonImmutable;
use Filament\Widgets\Widget;

class DailyTrafficWidget extends Widget
{
    use InteractsWithDashboardAnalytics;
    use LabelsCountries;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.dashboard.daily-traffic';

    protected ?string $placeholderHeight = '520px';

    /**
     * The table names registrations and signed-in accounts, so it is gated on the
     * user-metric permission rather than the content one, exactly like the
     * registrations chart it sits beside.
     */
    public static function canView(): bool
    {
        return static::canViewUserMetrics();
    }

    public string $country = AdminDashboardAnalyticsService::TRAFFIC_ALL_COUNTRIES;

    /**
     * @return array<string, mixed>|null
     */
    public function getTraffic(): ?array
    {
        $actor = static::dashboardActor();

        if ($actor === null) {
            return null;
        }

        return $this->resolveMetric(function () use ($actor): array {
            // Re-canonicalised at read time: a public Livewire property stays client-writable,
            // so `setCountry()` is not the only way a value arrives here.
            $this->country = $this->analytics()->canonicalTrafficCountry($this->country, $actor);

            return $this->analytics()->dailyTraffic($actor, $this->country);
        });
    }

    public function setCountry(string $country): void
    {
        abort_unless(static::canView(), 403);
        $actor = static::dashboardActor();
        abort_unless($actor !== null, 403);

        $this->country = $this->analytics()->canonicalTrafficCountry($country, $actor);
    }

    /**
     * @return array<int, array{key:string,label:string}>
     */
    public function getCountryOptions(): array
    {
        $options = [[
            'key' => AdminDashboardAnalyticsService::TRAFFIC_ALL_COUNTRIES,
            'label' => __('admin.dashboard.traffic.all_countries'),
        ]];

        $actor = static::dashboardActor();

        if ($actor === null) {
            return $options;
        }

        foreach ($this->analytics()->trafficCountries($actor) as $code) {
            $options[] = ['key' => $code, 'label' => $this->countryLabel($code)];
        }

        return $options;
    }

    public function selectedCountryLabel(): string
    {
        return $this->country === AdminDashboardAnalyticsService::TRAFFIC_ALL_COUNTRIES
            ? __('admin.dashboard.traffic.all_countries')
            : $this->countryLabel($this->country);
    }

    /**
     * @return array<int, string>
     */
    public function getMetricKeys(): array
    {
        return $this->analytics()->trafficMetrics();
    }

    public function formatAsOf(?string $asOf): string
    {
        return $asOf === null ? '—' : CarbonImmutable::parse($asOf)->setTimezone((string) config('app.timezone'))->format('H:i');
    }

    private const APPROXIMATE_METRICS = ['unique_visitors', 'depth'];

    public function formatValue(string $metric, int|float|null $value): string
    {
        if ($value === null) {
            return '—';
        }

        // Active players add an exact account count to a HyperLogLog guest estimate, and plays per
        // player is that estimate's quotient, so both carry the approximation mark the country
        // card gives the same population.
        $mark = in_array($metric, self::APPROXIMATE_METRICS, true) ? '≈ ' : '';

        if ($metric === 'depth') {
            return $mark.number_format((float) $value, 2, '.', ' ');
        }

        return $mark.number_format((int) $value, 0, '.', ' ');
    }

    /**
     * Named in render order and limited to the columns this panel shows: with the visitor cookie
     * off there is no page views column, so the copy would otherwise describe a column the reader
     * cannot see.
     */
    public function partialMetricsLabel(): string
    {
        return $this->metricList(AdminDashboardAnalyticsService::TRAFFIC_PARTIAL_METRICS);
    }

    /**
     * The note for one row, or null when it has nothing to say. It names only the columns whose
     * figure actually covers part of that day: plays per player prints no figure then, and with
     * guest counting paused neither does the players column, so a constant list would point at a
     * dash (`reports/traffic-players-country-20261020/2026-11-01-ui-ux-05.md` UI-01).
     *
     * @param  array<string, mixed>  $row
     */
    public function partialNote(array $row): ?string
    {
        if (($row['partial'] ?? []) === []) {
            return null;
        }

        $cells = (array) ($row['metrics'] ?? []);
        $named = array_values(array_filter(
            AdminDashboardAnalyticsService::TRAFFIC_PARTIAL_FIGURE_METRICS,
            fn (string $metric): bool => ($cells[$metric]['value'] ?? null) !== null,
        ));

        $metrics = $this->metricList($named);

        return $metrics === ''
            ? null
            : (string) __('admin.dashboard.traffic.partial', ['metrics' => $metrics]);
    }

    /**
     * @param  array<int, string>  $metrics
     */
    private function metricList(array $metrics): string
    {
        $labels = array_map(
            fn (string $metric): string => mb_strtolower((string) __('admin.dashboard.traffic.columns.'.$metric)),
            array_values(array_intersect($this->analytics()->trafficMetrics(), $metrics)),
        );

        if ($labels === []) {
            return '';
        }

        $last = array_pop($labels);

        return $labels === []
            ? $last
            : implode(', ', $labels).' '.__('admin.dashboard.traffic.list_and').' '.$last;
    }

    public function formatPerDay(string $metric, int|float|null $value): string
    {
        // The footer always prints a per-day average with two decimals, whatever the column's own
        // formatting is, and keeps the column's approximation mark.
        return $value === null
            ? '—'
            : (in_array($metric, self::APPROXIMATE_METRICS, true) ? '≈ ' : '').number_format((float) $value, 2, '.', ' ');
    }

    public function formatDelta(string $metric, int|float|null $delta): string
    {
        if ($delta === null) {
            return '—';
        }

        $formatted = $metric === 'depth'
            ? number_format(abs((float) $delta), 2, '.', ' ')
            : number_format(abs((int) $delta), 0, '.', ' ');

        if ((float) $delta > 0.0) {
            return '+'.$formatted;
        }

        return (float) $delta < 0.0 ? '-'.$formatted : '0';
    }

    public function formatPercent(?float $percent): string
    {
        if ($percent === null) {
            return '—';
        }

        $sign = $percent > 0.0 ? '+' : ($percent < 0.0 ? '-' : '');

        return $sign.number_format(abs($percent), 1, '.', ' ').'%';
    }

    public function deltaTone(int|float|null $delta): string
    {
        if ($delta === null || (float) $delta === 0.0) {
            return 'flat';
        }

        return (float) $delta > 0.0 ? 'up' : 'down';
    }
}
