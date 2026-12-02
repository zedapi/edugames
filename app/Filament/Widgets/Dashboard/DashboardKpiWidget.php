<?php

namespace App\Filament\Widgets\Dashboard;

use App\Filament\Widgets\Dashboard\Concerns\InteractsWithDashboardAnalytics;
use App\Support\Money;
use Filament\Widgets\Widget;

class DashboardKpiWidget extends Widget
{
    use InteractsWithDashboardAnalytics;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = 'full';

    protected string $view = 'filament.widgets.dashboard.kpi';

    protected ?string $placeholderHeight = '150px';

    public static function canView(): bool
    {
        return static::canViewUserMetrics()
            || static::canViewFinancialMetrics()
            || static::canViewSubscriptionMetrics()
            || static::canViewContentMetrics();
    }

    /**
     * Each card is resolved only when the actor holds its own permission, so a
     * missing permission means the underlying query never runs.
     *
     * @return array<int, array<string, mixed>>
     */
    public function getCards(): array
    {
        $actor = static::dashboardActor();

        if ($actor === null) {
            return [];
        }

        $cards = [];

        if (static::canViewUserMetrics()) {
            $users = $this->resolveMetric(fn (): array => $this->analytics()->users($actor));

            $cards[] = [
                'key' => 'users',
                'accent' => 'blue',
                'icon' => 'heroicon-o-users',
                'label' => __('admin.dashboard.kpi.users_label'),
                'value' => $users === null ? null : $this->formatCount($users['users_total']),
                'secondary' => $users === null || $users['admin_users'] === null
                    ? null
                    : __('admin.dashboard.kpi.users_secondary', [
                        'count' => $this->formatCount($users['admin_users']),
                    ]),
            ];
        }

        if (static::canViewSubscriptionMetrics()) {
            $subscriptions = $this->resolveMetric(fn (): array => $this->analytics()->subscriptions($actor));

            $cards[] = [
                'key' => 'subscriptions',
                'accent' => 'green',
                'icon' => 'heroicon-o-check-badge',
                'label' => __('admin.dashboard.kpi.subscriptions_label'),
                'value' => $subscriptions === null ? null : $this->formatCount($subscriptions['active_access_total']),
                'secondary' => $subscriptions === null
                    ? null
                    : __('admin.dashboard.kpi.subscriptions_secondary', [
                        'count' => $this->formatCount($subscriptions['gift']),
                    ]),
            ];
        }

        if (static::canViewFinancialMetrics()) {
            $currency = $this->resolveMetric(fn (): string => $this->analytics()->canonicalCurrency($actor, null));
            $sales = $currency === null
                ? null
                : $this->resolveMetric(fn (): array => $this->analytics()->sales($actor, $currency));

            $cards[] = [
                'key' => 'revenue',
                'accent' => 'blue',
                'icon' => 'heroicon-o-banknotes',
                'label' => __('admin.dashboard.kpi.revenue_label'),
                // The amount and its currency are split across the two lines:
                // "11 114 300 UZS" wrapped inside a quarter-width card and
                // stretched all four KPI tiles to fit the second line. Both
                // halves still come from one conversion, so they cannot drift.
                'value' => $sales === null
                    ? null
                    : Money::nonBreaking(Money::fromMinor((int) round($sales['total_net_amount_minor'] / 100) * 100)),
                'secondary' => $sales === null
                    ? null
                    : __('admin.dashboard.kpi.revenue_secondary', [
                        'currency' => $currency,
                        'count' => $this->formatCount($sales['total_count']),
                        'gross' => Money::nonBreaking(Money::fromMinor((int) round($sales['total_amount_minor'] / 100) * 100)),
                    ]),
            ];
        }

        if (static::canViewContentMetrics()) {
            $content = $this->resolveMetric(fn (): array => $this->analytics()->content($actor));

            $cards[] = [
                'key' => 'content',
                'accent' => 'amber',
                'icon' => 'heroicon-o-question-mark-circle',
                'label' => __('admin.dashboard.kpi.content_label'),
                'value' => $content === null ? null : $this->formatCount($content['questions']),
                // Game sets and quiz decks are separate products and are never
                // added together; both counts are named.
                'secondary' => $content === null
                    ? null
                    : __('admin.dashboard.kpi.content_secondary', [
                        'sets' => $this->formatCount($content['sets']),
                        'quiz' => $this->formatCount($content['quiz_sets']),
                    ]),
            ];
        }

        return $cards;
    }

    private function formatCount(int $value): string
    {
        return number_format($value, 0, '.', ' ');
    }
}
