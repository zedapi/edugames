<?php

namespace App\Filament\Resources\Withdrawals\Widgets;

use App\Models\Withdrawal;
use App\Services\Billing\AdminWithdrawalAnalyticsService;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;

class WithdrawalTimelineWidget extends ChartWidget
{
    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = 2;

    protected ?string $maxHeight = '360px';

    /** @see WithdrawalOverviewWidget::$pollingInterval */
    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return auth()->user()?->can('viewAny', Withdrawal::class) ?? false;
    }

    public function getHeading(): ?string
    {
        return __('admin.withdrawals.timeline');
    }

    public function getDescription(): ?string
    {
        return __('admin.withdrawals.timeline_description');
    }

    protected function getFilters(): ?array
    {
        return [
            '30d' => __('admin.withdrawals.periods.30d'),
            '90d' => __('admin.withdrawals.periods.90d'),
            '365d' => __('admin.withdrawals.periods.365d'),
            'all' => __('admin.withdrawals.periods.all'),
        ];
    }

    protected function getData(): array
    {
        $analytics = app(AdminWithdrawalAnalyticsService::class);
        $timeline = $analytics->timeline($this->filter ?: '30d');

        return [
            'datasets' => [
                [
                    'label' => __('admin.withdrawals.total_withdrawn'),
                    'data' => $timeline['paid_amounts'],
                    'borderColor' => '#dc2626',
                    'backgroundColor' => 'rgba(220, 38, 38, 0.12)',
                    'pointBackgroundColor' => '#dc2626',
                    'pointBorderColor' => '#ffffff',
                    'fill' => true,
                    'tension' => 0.35,
                ],
                [
                    'label' => __('admin.withdrawals.reserved_total'),
                    'data' => $timeline['reserved_amounts'],
                    'borderColor' => '#d97706',
                    'backgroundColor' => 'rgba(217, 119, 6, 0.08)',
                    'pointBackgroundColor' => '#d97706',
                    'pointBorderColor' => '#ffffff',
                    'fill' => false,
                    'tension' => 0.35,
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
                tooltip: {
                    callbacks: {
                        label: (context) => context.dataset.label + ': ' + new Intl.NumberFormat('uz-UZ').format(context.parsed.y || 0) + ' UZS',
                    },
                },
            },
            scales: {
                y: {
                    ticks: {
                        callback: (value) => new Intl.NumberFormat('uz-UZ').format(value || 0),
                    },
                },
            },
        }
        JS);
    }

    protected function getType(): string
    {
        return 'line';
    }
}
