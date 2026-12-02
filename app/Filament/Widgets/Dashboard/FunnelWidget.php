<?php

namespace App\Filament\Widgets\Dashboard;

use App\Filament\Widgets\Dashboard\Concerns\InteractsWithDashboardAnalytics;
use App\Support\DateLocale;
use Filament\Widgets\Widget;
use Illuminate\Support\Carbon;

class FunnelWidget extends Widget
{
    use InteractsWithDashboardAnalytics;

    public const STEP_COLORS = [
        'checkout_viewed' => '#2563eb',
        'checkout_start' => '#8b5cf6',
        'payment_success' => '#16a34a',
    ];

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = [
        'default' => 1,
        'md' => 2,
        'xl' => 1,
    ];

    protected string $view = 'filament.widgets.dashboard.funnel';

    protected ?string $placeholderHeight = '360px';

    /**
     * Reading the funnel means reading both who paid and who did not, so it
     * requires the payment permission rather than the user one.
     */
    public static function canView(): bool
    {
        return static::canViewFinancialMetrics();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getFunnel(): ?array
    {
        $actor = static::dashboardActor();

        if ($actor === null) {
            return null;
        }

        return $this->resolveMetric(fn (): array => $this->analytics()->funnel($actor));
    }

    /**
     * @return array<int, array{key:string,label:string,users:int,share:float,step_share:float,color:string}>
     */
    public function getSteps(): array
    {
        $funnel = $this->getFunnel();

        if ($funnel === null) {
            return [];
        }

        return array_map(fn (array $step): array => [
            'key' => $step['key'],
            'label' => __('admin.dashboard.funnel.steps.'.$step['key']),
            'users' => $step['users'],
            'share' => $step['share'],
            'step_share' => $step['step_share'],
            'color' => self::STEP_COLORS[$step['key']] ?? '#64748b',
        ], $funnel['steps']);
    }

    /**
     * @return array{members:int, guest_views:int}
     */
    public function getPricingReach(): array
    {
        return $this->getFunnel()['pricing'] ?? ['members' => 0, 'guest_views' => 0];
    }

    public function getCountedSince(): ?string
    {
        $since = $this->getFunnel()['counted_since'] ?? null;

        return is_string($since) ? Carbon::parse($since)->locale(DateLocale::carbon())->translatedFormat('j F Y') : null;
    }

    /**
     * @return array<int, array{label:string, total:int}>
     */
    public function getRejections(): array
    {
        $rows = [];

        foreach ($this->getFunnel()['rejections'] ?? [] as $context => $total) {
            [$stage, $field] = array_pad(explode(':', (string) $context, 2), 2, 'other');

            $rows[] = [
                'label' => __('admin.dashboard.funnel.rejection_stages.'.$stage).' · '.__('admin.dashboard.funnel.rejection_fields.'.$field),
                'total' => (int) $total,
            ];
        }

        return $rows;
    }

    public function formatCount(int $value): string
    {
        return number_format($value, 0, '.', ' ');
    }
}
