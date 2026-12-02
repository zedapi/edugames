<?php

namespace App\Filament\Widgets\Dashboard;

use App\Filament\Widgets\Dashboard\Concerns\ExposesChartToView;
use App\Filament\Widgets\Dashboard\Concerns\InteractsWithDashboardAnalytics;
use App\Services\Billing\AdminPaymentAnalyticsService;
use App\Support\Money;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;

class PaymentDynamicsWidget extends ChartWidget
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

    protected string $view = 'filament.widgets.dashboard.payment-dynamics';

    protected ?string $placeholderHeight = '760px';

    protected ?string $maxHeight = '300px';

    /**
     * The 5s ChartWidget default would re-run several aggregates per widget per
     * poll. These figures move slowly, and the service already serves a short
     * cached window, so refreshing is left to the actor.
     */
    protected ?string $pollingInterval = null;

    public string $currency = '';

    public static function canView(): bool
    {
        return static::canViewFinancialMetrics();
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
            '7d' => __('admin.dashboard.payments.periods.7d'),
            '30d' => __('admin.dashboard.payments.periods.30d'),
            '90d' => __('admin.dashboard.payments.periods.90d'),
            '180d' => __('admin.dashboard.payments.periods.180d'),
            '270d' => __('admin.dashboard.payments.periods.270d'),
            '365d' => __('admin.dashboard.payments.periods.365d'),
            'all' => __('admin.dashboard.payments.periods.all'),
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
     * One resolved dataset feeds the summary, chart, peak, caption and
     * accessible fallback table.
     *
     * @return array<string, mixed>|null
     */
    public function getTimeline(): ?array
    {
        $actor = static::dashboardActor();

        if ($actor === null) {
            return null;
        }

        return $this->resolveMetric(function () use ($actor): array {
            $currency = $this->analytics()->canonicalCurrency($actor, $this->currency ?: null);
            $this->currency = $currency;

            return $this->analytics()->paymentDynamics($actor, $this->getSelectedPeriod(), $currency);
        });
    }

    /**
     * Today, this week and this month for the same metric the chart plots.
     *
     * These are calendar windows measured from their boundary; the period chips
     * below are rolling windows. Both are confirmed net paid volume in the same
     * currency, which is why they live in one card rather than two: a separate
     * "Sales" card showed the identical figure under a different name.
     *
     * @return array<string, mixed>|null
     */
    public function getSales(): ?array
    {
        $actor = static::dashboardActor();

        if ($actor === null) {
            return null;
        }

        return $this->resolveMetric(function () use ($actor): array {
            $currency = $this->analytics()->canonicalCurrency($actor, $this->currency ?: null);

            return $this->analytics()->sales($actor, $currency);
        });
    }

    public function formatMoney(int|float $major): string
    {
        return Money::nonBreaking(Money::format((int) round($major * Money::SCALE), $this->currency ?: 'UZS'));
    }

    public function formatMinor(int $minor, string $currency): string
    {
        return Money::nonBreaking(Money::format($minor, $currency));
    }

    public function formatCount(int $value): string
    {
        return number_format($value, 0, '.', ' ');
    }

    /**
     * Period-specific chart styling, matching the established product
     * behaviour: short ranges read as bars, long ranges as smoothed lines.
     *
     * @return array{type:string,color:string,fill:string}
     */
    public function getChartStyle(): array
    {
        return match ($this->getSelectedPeriod()) {
            '7d' => ['type' => 'bar', 'color' => '#16a34a', 'fill' => 'rgba(22, 163, 74, 0.18)'],
            '30d' => ['type' => 'line', 'color' => '#2563eb', 'fill' => 'rgba(37, 99, 235, 0.16)'],
            '90d' => ['type' => 'bar', 'color' => '#f59e0b', 'fill' => 'rgba(245, 158, 11, 0.20)'],
            '180d' => ['type' => 'bar', 'color' => '#0891b2', 'fill' => 'rgba(8, 145, 178, 0.20)'],
            '270d' => ['type' => 'bar', 'color' => '#ef4444', 'fill' => 'rgba(239, 68, 68, 0.18)'],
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
        $peak = $timeline['peak_amount'];

        // The peak bucket is darkened so the peak is not signalled by the
        // caption alone. Colour is never the only cue: the caption names it.
        $pointColors = array_map(
            fn ($amount): string => $peak > 0 && $amount === $peak ? self::PEAK_COLOR : $style['color'],
            $timeline['amounts'],
        );

        return [
            'datasets' => [
                [
                    'label' => __('admin.dashboard.payments.revenue'),
                    'data' => $timeline['amounts'],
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
        // Filament renders this expression verbatim into an x-data HTML
        // attribute, so the JS must contain no double quotes: one would close
        // the attribute early and break the whole chart. The currency is
        // allowlisted to [A-Z]{3,8} upstream, so a single-quoted literal is
        // safe to interpolate.
        $currency = AdminPaymentAnalyticsService::isCurrencyCode($this->currency)
            ? $this->currency
            : 'UZS';

        return RawJs::make(<<<JS
        {
            plugins: {
                legend: { display: false },
                tooltip: {
                    callbacks: {
                        label: (context) => new Intl.NumberFormat(document.documentElement.lang || undefined)
                            .format(context.parsed.y || 0) + ' {$currency}',
                    },
                },
            },
            scales: {
                x: {
                    ticks: { maxRotation: 0, minRotation: 0, autoSkip: true },
                },
                y: {
                    beginAtZero: true,
                    ticks: {
                        precision: 0,
                        callback: (value) => new Intl.NumberFormat(document.documentElement.lang || undefined).format(value || 0),
                    },
                },
            },
        }
        JS);
    }
}
