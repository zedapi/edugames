<?php

namespace App\Filament\Widgets\Dashboard;

use App\Filament\Widgets\Dashboard\Concerns\InteractsWithDashboardAnalytics;
use Filament\Widgets\Widget;

class ContentBreakdownWidget extends Widget
{
    use InteractsWithDashboardAnalytics;

    public const GAME_COLORS = [
        'tug_of_war' => '#2563eb',
        'baraban' => '#8b5cf6',
        'match_pairs' => '#10b981',
        'grouping' => '#f59e0b',
        'jeopardy' => '#ec4899',
        'tickets' => '#0891b2',
        'true_false' => '#64748b',
        'odd_one_out' => '#84cc16',
    ];

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = [
        'default' => 1,
        'md' => 2,
        'xl' => 1,
    ];

    protected string $view = 'filament.widgets.dashboard.content-breakdown';

    protected ?string $placeholderHeight = '480px';

    public static function canView(): bool
    {
        return static::canViewContentMetrics();
    }

    /**
     * @return array<string, mixed>|null
     */
    public function getContent(): ?array
    {
        $actor = static::dashboardActor();

        if ($actor === null) {
            return null;
        }

        return $this->resolveMetric(fn (): array => $this->analytics()->content($actor));
    }

    /**
     * @return array<int, array{key:string,label:string,sets:int,questions:int,color:string,share:float}>
     */
    public function getRows(): array
    {
        $actor = static::dashboardActor();

        if ($actor === null) {
            return [];
        }

        $rows = $this->resolveMetric(fn (): array => $this->analytics()->contentByGame($actor));

        if ($rows === null) {
            return [];
        }

        $max = max(1, max(array_column($rows, 'questions') ?: [0]));

        return array_map(fn (array $row): array => [
            'key' => $row['key'],
            'label' => $row['label'],
            'sets' => $row['sets'],
            'questions' => $row['questions'],
            'color' => self::GAME_COLORS[$row['key']] ?? '#64748b',
            'share' => round($row['questions'] / $max * 100, 1),
        ], $rows);
    }

    public function formatCount(int $value): string
    {
        return number_format($value, 0, '.', ' ');
    }
}
