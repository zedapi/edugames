<?php

namespace App\Filament\Widgets\Dashboard;

use App\Models\DailyGuestExperimentStat;
use App\Services\Games\GuestPlayExperiment;
use Filament\Widgets\Widget;
use Illuminate\Support\Collection;

class GuestExperimentWidget extends Widget
{
    use Concerns\InteractsWithDashboardAnalytics;

    protected static bool $isLazy = false;

    protected int|string|array $columnSpan = [
        'default' => 1,
        'md' => 2,
        'xl' => 2,
    ];

    protected string $view = 'filament.widgets.dashboard.guest-experiment';

    public static function canView(): bool
    {
        return static::canViewUserMetrics();
    }

    /**
     * @return array{experiment:string,days:array<int,array<string,mixed>>,cumulative:array<int,array<string,mixed>>}|null
     */
    public function getStats(): ?array
    {
        $actor = static::dashboardActor();

        if ($actor === null) {
            return null;
        }

        return $this->resolveMetric(function (): array {
            $experiment = trim((string) config('edugames.guest_round_quota.experiment.id', ''));

            if ($experiment === '') {
                return ['experiment' => '', 'days' => [], 'cumulative' => []];
            }

            $rows = DailyGuestExperimentStat::query()
                ->where('experiment', $experiment)
                ->orderByDesc('stat_date')
                ->limit(42)
                ->get()
                ->groupBy(fn (DailyGuestExperimentStat $row): string => $row->stat_date->toDateString());

            $days = $rows->map(function (Collection $day, string $date): array {
                return [
                    'date' => $date,
                    'rows' => $day->sortBy('variant')->map(fn (DailyGuestExperimentStat $row): array => $this->row($row))->values()->all(),
                ];
            })->values()->all();

            $cumulative = [];

            foreach ([GuestPlayExperiment::CONTROL, GuestPlayExperiment::SOFT, GuestPlayExperiment::HARD] as $variant) {
                $variantRows = DailyGuestExperimentStat::query()
                    ->where('experiment', $experiment)
                    ->where('variant', $variant)
                    ->orderBy('stat_date')
                    ->get();

                if ($variantRows->isNotEmpty()) {
                    $cumulative[] = $this->cumulativeRow($variantRows);
                }
            }

            return compact('experiment', 'days', 'cumulative');
        });
    }

    /** @return array<string,mixed> */
    private function row(DailyGuestExperimentStat $row): array
    {
        return [
            'date' => $row->stat_date->toDateString(),
            'variant' => (string) $row->variant,
            'guests' => (int) $row->guests_count,
            'exposed' => (int) $row->exposed_count,
            'cumulative_guests' => (int) $row->cumulative_guests_count,
            'cumulative_exposed' => (int) $row->cumulative_exposed_count,
            'page_views' => (int) $row->play_page_views,
            'round_starts' => (int) $row->round_starts,
            'rounds_per_guest' => $row->guests_count > 0 ? $row->round_starts / $row->guests_count : null,
            'limit_reached' => (int) $row->limit_reached,
            'refusals' => (int) $row->refusals,
            'modal_delivered' => (int) $row->modal_delivered,
            'gate_clicks_google' => (int) $row->gate_clicks_google,
            'gate_clicks_register' => (int) $row->gate_clicks_register,
            'gate_clicks_login' => (int) $row->gate_clicks_login,
            'registrations' => (int) $row->registrations,
            'returned_next_day' => $row->returned_next_day === null ? null : (int) $row->returned_next_day,
            'return_rate' => $row->returned_next_day !== null && $row->guests_count > 0
                ? $row->returned_next_day / $row->guests_count
                : null,
        ];
    }

    /**
     * Daily counters are additive; HLL guest/exposed fields are already
     * cumulative in the latest folded row. Keeping those two concepts separate
     * prevents the dashboard from labelling one day's counters as a cumulative
     * experiment result.
     *
     * @param  Collection<int, DailyGuestExperimentStat>  $rows
     * @return array<string,mixed>
     */
    private function cumulativeRow(Collection $rows): array
    {
        /** @var DailyGuestExperimentStat $latest */
        $latest = $rows->last();
        $row = $this->row($latest);
        $sum = static fn (string $column): int => (int) $rows->sum(fn (DailyGuestExperimentStat $item): int => (int) $item->{$column});

        foreach ([
            'page_views',
            'round_starts',
            'limit_reached',
            'refusals',
            'modal_delivered',
            'gate_clicks_google',
            'gate_clicks_register',
            'gate_clicks_login',
            'registrations',
        ] as $column) {
            $row[$column] = $sum(match ($column) {
                'page_views' => 'play_page_views',
                'round_starts' => 'round_starts',
                'limit_reached' => 'limit_reached',
                'refusals' => 'refusals',
                'modal_delivered' => 'modal_delivered',
                'gate_clicks_google' => 'gate_clicks_google',
                'gate_clicks_register' => 'gate_clicks_register',
                'gate_clicks_login' => 'gate_clicks_login',
                default => 'registrations',
            });
        }

        $row['guests'] = $row['cumulative_guests'];
        $row['rounds_per_guest'] = $row['cumulative_guests'] > 0
            ? $row['round_starts'] / $row['cumulative_guests']
            : null;
        $returnRows = $rows->filter(fn (DailyGuestExperimentStat $item): bool => $item->returned_next_day !== null);
        $returnDenominator = (int) $returnRows->sum(fn (DailyGuestExperimentStat $item): int => (int) $item->guests_count);
        $returned = (int) $returnRows->sum(fn (DailyGuestExperimentStat $item): int => (int) $item->returned_next_day);
        $row['returned_next_day'] = $returnRows->isNotEmpty() ? $returned : null;
        $row['return_rate'] = $returnDenominator > 0 ? $returned / $returnDenominator : null;
        $row['return_denominator'] = $returnDenominator;

        return $row;
    }

    public function formatCount(int $value): string
    {
        return number_format($value, 0, '.', ' ');
    }

    public function formatPercent(?float $value): string
    {
        return $value === null ? '—' : number_format($value * 100, 2, '.', '').'%';
    }
}
