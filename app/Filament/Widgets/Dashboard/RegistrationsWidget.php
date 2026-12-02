<?php

namespace App\Filament\Widgets\Dashboard;

use App\Filament\Widgets\Dashboard\Concerns\ExposesChartToView;
use App\Filament\Widgets\Dashboard\Concerns\InteractsWithDashboardAnalytics;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;

class RegistrationsWidget extends ChartWidget
{
    /**
     * Amber rather than near-black: the peak marker has to stay visible on the dark
     * chart surface too, where #0f172a is the surface itself.
     */
    private const PEAK_COLOR = '#d97706';

    use ExposesChartToView;
    use InteractsWithDashboardAnalytics;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = [
        'default' => 1,
        'md' => 2,
        'xl' => 1,
    ];

    protected string $view = 'filament.widgets.dashboard.registrations';

    protected ?string $placeholderHeight = '640px';

    protected ?string $maxHeight = '300px';

    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return static::canViewUserMetrics();
    }

    public function mount(): void
    {
        $this->filter = '7d';
        parent::mount();
    }

    /**
     * @return array<string, string>
     */
    protected function getFilters(): ?array
    {
        return [
            '7d' => __('admin.dashboard.registrations.periods.7d'),
            '30d' => __('admin.dashboard.registrations.periods.30d'),
            '90d' => __('admin.dashboard.registrations.periods.90d'),
            '180d' => __('admin.dashboard.registrations.periods.180d'),
            '270d' => __('admin.dashboard.registrations.periods.270d'),
            '365d' => __('admin.dashboard.registrations.periods.365d'),
            'all' => __('admin.dashboard.registrations.periods.all'),
        ];
    }

    /**
     * Server-side allowlist. $filter is a public Livewire property, so an
     * arbitrary value can arrive from the browser.
     */
    public function setPeriod(string $period): void
    {
        abort_unless(static::canView(), 403);

        $this->filter = $this->analytics()->canonicalPeriod($period);
        $this->cachedData = null;
        $this->dataChecksum = $this->generateDataChecksum();
    }

    public function getSelectedPeriod(): string
    {
        return $this->analytics()->canonicalPeriod($this->filter);
    }

    /**
     * @return array{today:int,yesterday:int,week:int,month:int}|null
     */
    public function getRegistrations(): ?array
    {
        $actor = static::dashboardActor();

        if ($actor === null) {
            return null;
        }

        return $this->resolveMetric(fn (): array => $this->analytics()->registrations($actor));
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getTimeline(): ?array
    {
        $actor = static::dashboardActor();

        if ($actor === null) {
            return null;
        }

        return $this->resolveMetric(
            fn (): array => $this->analytics()->registrationDynamics($actor, $this->getSelectedPeriod()),
        );
    }

    public function formatCount(int|float $value): string
    {
        return number_format((float) $value, 0, '.', ' ');
    }

    /**
     * A daily average below one account is a real figure, not zero; rounding it
     * to a whole number reported "0" for a month that gained five accounts.
     */
    public function formatAverage(int|float $value): string
    {
        $value = (float) $value;
        $decimals = $value > 0 && $value < 10 && fmod($value, 1.0) !== 0.0 ? 1 : 0;

        return number_format($value, $decimals, '.', ' ');
    }

    /**
     * Short ranges read as bars, long ranges as a smoothed line, matching the
     * established payment trend behaviour.
     *
     * @return array{type:string,color:string,fill:string}
     */
    public function getChartStyle(): array
    {
        return match ($this->getSelectedPeriod()) {
            '7d' => ['type' => 'bar', 'color' => '#2563eb', 'fill' => 'rgba(37, 99, 235, 0.18)'],
            '30d' => ['type' => 'line', 'color' => '#2563eb', 'fill' => 'rgba(37, 99, 235, 0.16)'],
            '90d' => ['type' => 'bar', 'color' => '#4f46e5', 'fill' => 'rgba(79, 70, 229, 0.20)'],
            '180d' => ['type' => 'bar', 'color' => '#0891b2', 'fill' => 'rgba(8, 145, 178, 0.20)'],
            '270d' => ['type' => 'bar', 'color' => '#7c3aed', 'fill' => 'rgba(124, 58, 237, 0.18)'],
            '365d' => ['type' => 'line', 'color' => '#8b5cf6', 'fill' => 'rgba(139, 92, 246, 0.16)'],
            default => ['type' => 'line', 'color' => '#64748b', 'fill' => 'rgba(100, 116, 139, 0.16)'],
        };
    }

    protected function getType(): string
    {
        return $this->getChartStyle()['type'];
    }

    /**
     * @return array<string, mixed>
     */
    protected function getData(): array
    {
        $timeline = $this->getTimeline();

        if ($timeline === null) {
            return ['datasets' => [], 'labels' => []];
        }

        $style = $this->getChartStyle();
        $peak = $timeline['peak_count'];

        // The peak bucket is darkened so the peak is not signalled by the
        // caption alone. Colour is never the only cue: the caption names it.
        $pointColors = array_map(
            fn (int $count): string => $peak > 0 && $count === $peak ? self::PEAK_COLOR : $style['color'],
            $timeline['counts'],
        );

        return [
            'datasets' => [
                [
                    'label' => __('admin.dashboard.registrations.legend'),
                    'data' => $timeline['counts'],
                    'fill' => $style['type'] === 'line',
                    'borderColor' => $style['type'] === 'bar' ? $pointColors : $style['color'],
                    'backgroundColor' => $style['type'] === 'bar' ? $pointColors : $style['fill'],
                    'pointBackgroundColor' => $pointColors,
                    'tension' => 0.35,
                    'borderRadius' => 8,
                ],
            ],
            'labels' => $timeline['labels'],
        ];
    }

    protected function getOptions(): array|RawJs|null
    {
        return RawJs::make(<<<'JS'
        {
            plugins: {
                legend: { display: false },
            },
            scales: {
                x: { ticks: { maxRotation: 0, minRotation: 0, autoSkip: true } },
                y: { beginAtZero: true, ticks: { precision: 0 } },
            },
        }
        JS);
    }
}
