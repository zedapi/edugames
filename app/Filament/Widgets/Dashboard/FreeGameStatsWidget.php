<?php

namespace App\Filament\Widgets\Dashboard;

use App\Filament\Widgets\Dashboard\Concerns\ExposesChartToView;
use App\Filament\Widgets\Dashboard\Concerns\InteractsWithDashboardAnalytics;
use App\Services\Admin\AdminDashboardAnalyticsService;
use App\Support\DateLocale;
use Carbon\CarbonImmutable;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;

class FreeGameStatsWidget extends ChartWidget
{
    use ExposesChartToView;
    use InteractsWithDashboardAnalytics;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = [
        'default' => 1,
        'md' => 2,
        'xl' => 1,
    ];

    protected string $view = 'filament.widgets.dashboard.free-games';

    protected ?string $placeholderHeight = '620px';

    protected ?string $maxHeight = '360px';

    protected ?string $pollingInterval = null;

    public string $gameKey = AdminDashboardAnalyticsService::FREE_GAME_ALL;

    public string $range = 'daily';

    public static function canView(): bool
    {
        return static::canViewContentMetrics();
    }

    /**
     * @return array<int, array{key:string,label:string}>
     */
    public function getGameOptions(): array
    {
        return array_merge(
            [['key' => AdminDashboardAnalyticsService::FREE_GAME_ALL, 'label' => __('admin.dashboard.games.all_games')]],
            $this->analytics()->freeGameCatalog(),
        );
    }

    /**
     * @return array<int, array{key:string,label:string}>
     */
    public function getRangeOptions(): array
    {
        return [
            ['key' => 'daily', 'label' => __('admin.dashboard.games.ranges.daily')],
            ['key' => 'weekly', 'label' => __('admin.dashboard.games.ranges.weekly')],
            ['key' => 'monthly', 'label' => __('admin.dashboard.games.ranges.monthly')],
        ];
    }

    public function setGame(string $gameKey): void
    {
        abort_unless(static::canView(), 403);

        $this->gameKey = $this->analytics()->canonicalGameKey($gameKey);
        $this->refreshChart();
    }

    public function setRange(string $range): void
    {
        abort_unless(static::canView(), 403);

        $this->range = $this->analytics()->canonicalGameRange($range);
        $this->refreshChart();
    }

    private function refreshChart(): void
    {
        $this->cachedData = null;
        $this->dataChecksum = $this->generateDataChecksum();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getStats(): ?array
    {
        $actor = static::dashboardActor();

        if ($actor === null) {
            return null;
        }

        return $this->resolveMetric(function () use ($actor): array {
            $this->gameKey = $this->analytics()->canonicalGameKey($this->gameKey);
            $this->range = $this->analytics()->canonicalGameRange($this->range);

            return $this->analytics()->freeGames($actor, $this->gameKey, $this->range);
        });
    }

    public function formatCount(int $value): string
    {
        return number_format($value, 0, '.', ' ');
    }

    public function formatDate(?string $date): ?string
    {
        if ($date === null) {
            return null;
        }

        return CarbonImmutable::parse($date)
            ->locale(DateLocale::carbon())
            ->translatedFormat('d M Y');
    }

    protected function getType(): string
    {
        return $this->range === 'monthly' ? 'line' : 'bar';
    }

    /**
     * @return array<string, mixed>
     */
    protected function getData(): array
    {
        $stats = $this->getStats();

        if ($stats === null) {
            return ['datasets' => [], 'labels' => []];
        }

        $peak = $stats['peak_value'];
        $colors = array_map(
            fn (int $value): string => $peak > 0 && $value === $peak ? '#047857' : '#10b981',
            $stats['values'],
        );

        return [
            'datasets' => [
                [
                    'label' => __('admin.dashboard.games.legend'),
                    'data' => $stats['values'],
                    'fill' => $this->range === 'monthly',
                    'backgroundColor' => $this->range === 'monthly' ? 'rgba(16, 185, 129, 0.16)' : $colors,
                    'borderColor' => $this->range === 'monthly' ? '#10b981' : $colors,
                    'pointBackgroundColor' => $colors,
                    'tension' => 0.35,
                    'borderRadius' => 8,
                ],
            ],
            'labels' => $stats['labels'],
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
