<?php

namespace App\Filament\Widgets\Dashboard;

use App\Filament\Widgets\Dashboard\Concerns\ExposesChartToView;
use App\Filament\Widgets\Dashboard\Concerns\InteractsWithDashboardAnalytics;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;

class SubscriptionStatusWidget extends ChartWidget
{
    use ExposesChartToView;
    use InteractsWithDashboardAnalytics;

    public const SEGMENT_COLORS = [
        'active_paid' => '#34d399',
        'gift' => '#ec4899',
        'expired' => '#f87171',
        'free' => '#9ca3af',
    ];

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = [
        'default' => 1,
        'md' => 2,
        'xl' => 1,
    ];

    protected string $view = 'filament.widgets.dashboard.subscription-status';

    protected ?string $placeholderHeight = '520px';

    protected ?string $maxHeight = '300px';

    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return static::canViewSubscriptionMetrics();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getSubscriptions(): ?array
    {
        $actor = static::dashboardActor();

        if ($actor === null) {
            return null;
        }

        return $this->resolveMetric(fn (): array => $this->analytics()->subscriptions($actor));
    }

    /**
     * @return array<int, array{key:string,label:string,value:int,color:string}>
     */
    public function getSegments(): array
    {
        $subscriptions = $this->getSubscriptions();

        if ($subscriptions === null) {
            return [];
        }

        return array_map(fn (string $key): array => [
            'key' => $key,
            'label' => __('admin.dashboard.subscriptions.segments.'.$key),
            'value' => (int) $subscriptions[$key],
            'color' => self::SEGMENT_COLORS[$key],
        ], array_keys(self::SEGMENT_COLORS));
    }

    public function hasAnySegmentData(): bool
    {
        foreach ($this->getSegments() as $segment) {
            if ($segment['value'] > 0) {
                return true;
            }
        }

        return false;
    }

    public function formatCount(int $value): string
    {
        return number_format($value, 0, '.', ' ');
    }

    protected function getType(): string
    {
        return 'doughnut';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getData(): array
    {
        // A doughnut with a fabricated slice of 1 would read as real data. The
        // view renders a localized empty state instead.
        if (! $this->hasAnySegmentData()) {
            return ['datasets' => [], 'labels' => []];
        }

        $segments = $this->getSegments();

        return [
            'datasets' => [
                [
                    'label' => __('admin.dashboard.subscriptions.legend'),
                    'data' => array_column($segments, 'value'),
                    'backgroundColor' => array_column($segments, 'color'),
                    'borderWidth' => 0,
                ],
            ],
            'labels' => array_column($segments, 'label'),
        ];
    }

    protected function getOptions(): array|RawJs|null
    {
        return RawJs::make(<<<'JS'
        {
            cutout: '68%',
            plugins: {
                legend: { display: false },
            },
        }
        JS);
    }
}
