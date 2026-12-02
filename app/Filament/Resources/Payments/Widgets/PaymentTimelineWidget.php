<?php

namespace App\Filament\Resources\Payments\Widgets;

use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Models\Payment;
use App\Services\Billing\AdminPaymentAnalyticsService;
use Filament\Support\RawJs;
use Filament\Widgets\ChartWidget;
use Filament\Widgets\Concerns\InteractsWithPageTable;

class PaymentTimelineWidget extends ChartWidget
{
    use InteractsWithPageTable;

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = 3;

    protected ?string $maxHeight = '360px';

    /** @see PaymentOverviewWidget::$pollingInterval */
    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return auth()->user()?->can('viewAny', Payment::class) ?? false;
    }

    protected function getTablePage(): string
    {
        return ListPayments::class;
    }

    public function getHeading(): ?string
    {
        return __('admin.payments.timeline');
    }

    public function getDescription(): ?string
    {
        return __('admin.payments.timeline_description');
    }

    protected function getFilters(): ?array
    {
        return [
            '7d' => __('admin.payments.periods.7d'),
            '30d' => __('admin.payments.periods.30d'),
            '90d' => __('admin.payments.periods.90d'),
            '365d' => __('admin.payments.periods.365d'),
            'all' => __('admin.payments.periods.all'),
        ];
    }

    protected function getData(): array
    {
        $analytics = app(AdminPaymentAnalyticsService::class);
        $query = $this->getPageTableQuery();
        $range = (string) ($this->filter ?? '');
        $timeline = $analytics->timeline(
            $query,
            array_key_exists($range, $this->getFilters() ?? []) ? $range : '30d',
            $analytics->primaryCurrency($query),
        );

        return [
            'datasets' => [
                [
                    'label' => __('admin.payments.total_paid'),
                    'data' => $timeline['amounts'],
                    'fill' => true,
                    'borderColor' => '#2563eb',
                    'backgroundColor' => 'rgba(37, 99, 235, 0.12)',
                    'pointBackgroundColor' => '#2563eb',
                    'pointBorderColor' => '#ffffff',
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
                legend: {
                    display: false,
                },
                tooltip: {
                    callbacks: {
                        label: (context) => new Intl.NumberFormat('uz-UZ').format(context.parsed.y || 0) + ' UZS',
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
