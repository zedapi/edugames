<?php

namespace App\Filament\Widgets\Dashboard;

use App\Filament\Widgets\Dashboard\Concerns\InteractsWithDashboardAnalytics;
use Filament\Widgets\Widget;

/**
 * Work waiting on a human. This is the one card that makes the dashboard
 * actionable rather than purely historical.
 */
class QueuesWidget extends Widget
{
    use InteractsWithDashboardAnalytics;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.dashboard.queues';

    protected ?string $placeholderHeight = '190px';

    /**
     * Permission-only: canView() must not run the queue queries it guards.
     */
    public static function canView(): bool
    {
        return static::actorCan(
            'withdrawals_view', 'withdrawals_manage',
            'support_view', 'support_reply', 'support_assign',
            'payments_view', 'payments_manage',
        );
    }

    /**
     * @return array<int, array{key:string,label:string,count:int,oldest_days:int|null,tone:string,icon:string}>
     */
    public function getQueues(): array
    {
        $actor = static::dashboardActor();

        if ($actor === null) {
            return [];
        }

        $rows = $this->resolveMetric(fn (): array => $this->analytics()->queues($actor));

        if ($rows === null) {
            return [];
        }

        $icons = [
            'withdrawals' => 'heroicon-o-banknotes',
            'support' => 'heroicon-o-lifebuoy',
            'refunds' => 'heroicon-o-receipt-refund',
        ];

        return array_map(fn (array $row): array => [
            'key' => $row['key'],
            'label' => __('admin.dashboard.queues.'.$row['key']),
            'count' => $row['count'],
            'oldest_days' => $row['oldest_days'],
            'tone' => $row['count'] === 0 ? 'idle' : (($row['oldest_days'] ?? 0) >= 3 ? 'alert' : 'active'),
            'icon' => $icons[$row['key']] ?? 'heroicon-o-inbox',
        ], $rows);
    }

    public function formatCount(int $value): string
    {
        return number_format($value, 0, '.', ' ');
    }
}
