<?php

namespace App\Filament\Resources\Payments\Widgets;

use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Models\Payment;
use App\Services\Billing\AdminPaymentAnalyticsService;
use Filament\Widgets\Concerns\InteractsWithPageTable;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class PaymentOverviewWidget extends StatsOverviewWidget
{
    use InteractsWithPageTable;

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = 1;

    /**
     * StatsOverviewWidget polls every 5s by default. These stats are uncached
     * SUM/COUNT aggregates over the whole payments table, so the default would
     * re-run them for every open admin tab three times a minute.
     */
    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return auth()->user()?->can('viewAny', Payment::class) ?? false;
    }

    protected function getTablePage(): string
    {
        return ListPayments::class;
    }

    public static function unsettledSuffix(AdminPaymentAnalyticsService $analytics, string|float|int $amount, string $currency): string
    {
        return (float) $amount > 0
            ? ' · '.__('admin.payments.unsettled_inline', ['amount' => $analytics->formatMoney($amount, $currency)])
            : '';
    }

    protected function getStats(): array
    {
        $analytics = app(AdminPaymentAnalyticsService::class);
        $query = $this->getPageTableQuery();
        $currency = $analytics->primaryCurrency($query);
        $overview = $analytics->overview($query, $currency);

        return [
            Stat::make(__('admin.payments.total_paid'), $analytics->formatMoney($overview['paid_amount'], $currency))
                ->icon('heroicon-o-banknotes')
                ->description(number_format($overview['paid_count'], 0, '.', ' ').' '.__('billing.statuses.paid'))
                ->color('success'),
            Stat::make(__('admin.payments.net_received'), $analytics->formatMoney($overview['net_amount'], $currency))
                ->icon('heroicon-o-wallet')
                ->description(__('admin.payments.net_received_description', [
                    'fee' => $analytics->formatMoney($overview['fee_amount'], $currency),
                    'tax' => $analytics->formatMoney($overview['tax_amount'], $currency),
                ]).self::unsettledSuffix($analytics, $overview['unsettled_amount'], $currency))
                ->color('success'),
            Stat::make(__('admin.payments.month_paid'), $analytics->formatMoney($overview['month_paid_amount'], $currency))
                ->icon('heroicon-o-calendar-days')
                ->description(__('admin.payments.net_inline', [
                    'amount' => $analytics->formatMoney($overview['month_net_amount'], $currency),
                ]).' · '.number_format($overview['month_paid_count'], 0, '.', ' ').' '.__('billing.statuses.paid'))
                ->color('info'),
            Stat::make(__('admin.payments.pending'), number_format($overview['pending_count'], 0, '.', ' '))
                ->icon('heroicon-o-clock')
                ->description($analytics->formatMoney($overview['pending_amount'], $currency))
                ->color('warning'),
            Stat::make(__('admin.payments.average_paid'), $analytics->formatMoney($overview['average_paid_amount'], $currency))
                ->icon('heroicon-o-currency-dollar')
                ->description(__('admin.payments.average_paid_description'))
                ->color('gray'),
            Stat::make(__('admin.payments.refund_review_status'), number_format($overview['refund_review_count'], 0, '.', ' '))
                ->icon('heroicon-o-exclamation-triangle')
                ->description(__('admin.payments.refund_review_oldest_minutes', [
                    'minutes' => (int) ceil($overview['refund_review_oldest_age_seconds'] / 60),
                ]))
                ->color($overview['refund_review_count'] > 0 ? 'danger' : 'success'),
        ];
    }
}
