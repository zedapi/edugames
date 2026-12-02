<?php

namespace App\Filament\Widgets\Organizations;

use App\Models\Organization;
use App\Services\Organizations\OrganizationMetricsService;
use App\Support\OrganizationSupport;
use Filament\Widgets\StatsOverviewWidget;
use Filament\Widgets\StatsOverviewWidget\Stat;
use Illuminate\Support\Facades\Auth;

class OrganizationMetricsWidget extends StatsOverviewWidget
{
    protected ?string $pollingInterval = null;

    public static function canView(): bool
    {
        return OrganizationSupport::isEnabled()
            && (Auth::user()?->can('viewAny', Organization::class) ?? false);
    }

    /**
     * @return array<int, Stat>
     */
    protected function getStats(): array
    {
        $metrics = app(OrganizationMetricsService::class)->platform();
        $rate = (int) round($metrics['seat_activation_rate'] * 100);

        return [
            // The figure is a platform-wide sum, not one school's: the caption
            // names how many licensed organizations it adds up, so it can never
            // be read as belonging to whichever row the table happens to show.
            Stat::make(__('organization.admin.metrics.seat_activation'), $rate.'%')
                ->description(__('organization.admin.metrics.seats_of', [
                    'used' => $metrics['seats_used'],
                    'paid' => $metrics['seats_paid'],
                ]).' · '.__('organization.admin.metrics.seats_scope', [
                    'count' => $metrics['organizations_active'],
                ]))
                ->color($rate >= 70 ? 'success' : 'warning'),

            Stat::make(__('organization.admin.metrics.stale_invites'), (string) $metrics['invites_pending_stale'])
                ->description(__('organization.admin.metrics.stale_invites_hint'))
                ->color($metrics['invites_pending_stale'] > 0 ? 'warning' : 'success'),

            Stat::make(__('organization.admin.metrics.expiring'), (string) $metrics['licences_expiring_soon'])
                ->description(__('organization.admin.metrics.expiring_hint'))
                ->color($metrics['licences_expiring_soon'] > 0 ? 'warning' : 'success'),

            Stat::make(__('organization.admin.metrics.dso'), (string) $metrics['invoice_dso_days'])
                ->description(__('organization.admin.metrics.dso_hint', [
                    'count' => $metrics['invoices_outstanding'],
                ]))
                ->color('gray'),
        ];
    }
}
