<?php

namespace App\Filament\Widgets\Dashboard;

use App\Filament\Widgets\Dashboard\Concerns\InteractsWithDashboardAnalytics;
use Filament\Widgets\Widget;

class PlanBreakdownWidget extends Widget
{
    use InteractsWithDashboardAnalytics;

    public const PLAN_COLORS = [
        'free' => '#9ca3af',
        'plus' => '#3b82f6',
        'premium' => '#8b5cf6',
        'vip' => '#f59e0b',
        'gift' => '#ec4899',
        'other' => '#64748b',
    ];

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = [
        'default' => 1,
        'md' => 2,
        'xl' => 1,
    ];

    protected string $view = 'filament.widgets.dashboard.plan-breakdown';

    protected ?string $placeholderHeight = '360px';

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
     * Every eligible user is assigned exactly once, so the rows always sum to
     * the eligible population.
     *
     * @return array<int, array{key:string,label:string,value:int,color:string,share:float}>
     */
    public function getRows(): array
    {
        $subscriptions = $this->getSubscriptions();

        if ($subscriptions === null) {
            return [];
        }

        $total = max(1, (int) $subscriptions['eligible_total']);
        $rows = [];

        foreach (self::PLAN_COLORS as $code => $color) {
            $value = (int) ($subscriptions['plans'][$code] ?? 0);

            if ($value === 0 && $code === 'other') {
                continue;
            }

            $rows[] = [
                'key' => $code,
                'label' => $code === 'other'
                    ? __('admin.dashboard.plans.other')
                    : __('admin.dashboard.plans.codes.'.$code),
                'value' => $value,
                'color' => $color,
                'share' => round($value / $total * 100, 1),
            ];
        }

        return $rows;
    }

    public function formatCount(int $value): string
    {
        return number_format($value, 0, '.', ' ');
    }
}
