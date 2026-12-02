<?php

namespace App\Filament\Resources\Withdrawals\Widgets;

use App\Models\Withdrawal;
use App\Services\Billing\AdminWithdrawalAnalyticsService;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class WithdrawalOverviewWidget extends StatsOverviewWidget
{
    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = 1;

    /**
     * StatsOverviewWidget polls every 5s by default, and
     * AdminWithdrawalAnalyticsService does not cache. The default would re-run
     * these aggregates for every open admin tab three times a minute.
     */
    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return auth()->user()?->can('viewAny', Withdrawal::class) ?? false;
    }

    protected function getStats(): array
    {
        $analytics = app(AdminWithdrawalAnalyticsService::class);
        $overview = $analytics->overview();

        return [
            Stat::make(__('admin.withdrawals.confirmed_revenue'), $analytics->formatMoney($overview['revenue_amount']))
                ->icon('heroicon-o-banknotes')
                ->description(number_format($overview['revenue_count'], 0, '.', ' ').' '.__('billing.statuses.paid'))
                ->color('success'),
            Stat::make(__('admin.withdrawals.total_withdrawn'), $analytics->formatMoney($overview['withdrawn_amount']))
                ->icon('heroicon-o-arrow-trending-down')
                ->description(number_format($overview['withdrawn_count'], 0, '.', ' ').' '.__('admin.withdrawals.statuses.paid'))
                ->color('danger'),
            Stat::make(__('admin.withdrawals.reserved_total'), $analytics->formatMoney($overview['reserved_amount']))
                ->icon('heroicon-o-clock')
                ->description(number_format($overview['reserved_count'], 0, '.', ' ').' '.__('admin.withdrawals.reserved_description'))
                ->color('warning'),
            Stat::make(__('admin.withdrawals.available_balance'), $analytics->formatMoney($overview['available_amount']))
                ->icon('heroicon-o-wallet')
                ->description(__('admin.withdrawals.available_description'))
                ->color('info'),
        ];
    }
}
