<?php

namespace App\Filament\Resources\Payments\Widgets;

use App\Filament\Resources\Payments\Pages\ListPayments;
use App\Models\Payment;
use App\Services\Billing\AdminPaymentAnalyticsService;
use Filament\Schemas\Components\Component;
use Filament\Schemas\Components\Section;
use Filament\Widgets\Concerns\InteractsWithPageTable;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;

class PaymentProvidersWidget extends StatsOverviewWidget
{
    use InteractsWithPageTable;

    protected int|string|array $columnSpan = 'full';

    protected static ?int $sort = 2;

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

    protected function getHeading(): ?string
    {
        return __('admin.payments.providers');
    }

    protected function getDescription(): ?string
    {
        return __('admin.payments.providers_description');
    }

    public function getSectionContentComponent(): Component
    {
        return Section::make()
            ->heading($this->getHeading())
            ->description($this->getDescription())
            ->schema($this->getCachedStats())
            ->columns($this->getColumns())
            ->contained()
            ->gridContainer();
    }

    protected function getStats(): array
    {
        $analytics = app(AdminPaymentAnalyticsService::class);
        $query = $this->getPageTableQuery();
        $currency = $analytics->primaryCurrency($query);

        return $analytics
            ->providers($query, $currency)
            ->map(fn (array $provider): Stat => Stat::make($provider['name'], $analytics->formatMoney($provider['net_amount'], $currency))
                ->icon('heroicon-o-credit-card')
                ->description(
                    __($provider['fee_unknown'] ? 'admin.payments.provider_breakdown_fee_unknown' : 'admin.payments.provider_breakdown', [
                        'gross' => $analytics->formatMoney($provider['paid_amount'], $currency),
                        'fee' => $analytics->formatMoney($provider['fee_amount'], $currency),
                        'tax' => $analytics->formatMoney($provider['tax_amount'], $currency),
                    ])
                    .PaymentOverviewWidget::unsettledSuffix($analytics, $provider['unsettled_amount'], $currency)
                    .' · '
                    .number_format($provider['paid_count'], 0, '.', ' ')
                    .' '.__('billing.statuses.paid')
                    .' / '
                    .number_format($provider['pending_count'], 0, '.', ' ')
                    .' '.__('billing.statuses.pending')
                )
                ->color(self::providerColor($provider['code'])))
            ->all();
    }

    private static function providerColor(string $code): string
    {
        return match ($code) {
            'paynet' => 'success',
            'click', 'click_card' => 'info',
            'lemon_squeezy' => 'warning',
            default => 'gray',
        };
    }
}
