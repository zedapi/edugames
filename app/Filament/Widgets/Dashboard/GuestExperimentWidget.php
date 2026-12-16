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

    /**
     * The daily counters that add up across the whole experiment, named as the
     * view reads them and as the grouped aggregate aliases them.
     */
    private const CUMULATIVE_SUMS = [
        'page_views',
        'round_starts',
        'limit_reached',
        'refusals',
        'modal_delivered',
        'gate_clicks_google',
        'gate_clicks_register',
        'gate_clicks_login',
        'registrations',
        'registrations_exposed',
    ];

    public static function canView(): bool
    {
        return static::canViewUserMetrics();
    }

    /**
     * @return array{experiment:string,days:array<int,array<string,mixed>>,cumulative:array<int,array<string,mixed>>,countingFrom:string,cutoverPending:bool}|null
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
                return [
                    'experiment' => '',
                    'days' => [],
                    'cumulative' => [],
                    'countingFrom' => GuestPlayExperiment::COUNTING_RULE_FROM,
                    'cutoverPending' => false,
                ];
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

            $variants = [GuestPlayExperiment::CONTROL, GuestPlayExperiment::SOFT, GuestPlayExperiment::HARD];
            $totals = $this->cumulativeTotals($experiment, $variants);
            $firstDay = $this->firstDay($totals);
            $countingFrom = max(GuestPlayExperiment::COUNTING_RULE_FROM, (string) $firstDay);
            $cutoverPending = $firstDay !== null && $firstDay < GuestPlayExperiment::COUNTING_RULE_FROM;
            $cumulative = [];

            foreach ($variants as $variant) {
                $latest = DailyGuestExperimentStat::query()
                    ->where('experiment', $experiment)
                    ->where('variant', $variant)
                    ->orderByDesc('stat_date')
                    ->first();

                if ($latest !== null) {
                    $cumulative[] = $this->cumulativeRow($latest, $totals[$variant] ?? []);
                }
            }

            return compact('experiment', 'days', 'cumulative', 'countingFrom', 'cutoverPending');
        });
    }

    /**
     * @param  array<string, array<string, mixed>>  $totals
     */
    private function firstDay(array $totals): ?string
    {
        $days = array_filter(array_map(
            static fn (array $row): string => substr((string) ($row['first_day'] ?? ''), 0, 10),
            $totals,
        ));

        return $days === [] ? null : min($days);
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
            'registrations_exposed' => (int) $row->registrations_exposed,
            'returned_next_day' => $row->returned_next_day === null ? null : (int) $row->returned_next_day,
            'return_rate' => $row->returned_next_day !== null && $row->guests_count > 0
                ? $row->returned_next_day / $row->guests_count
                : null,
        ];
    }

    /**
     * One grouped aggregate per experiment instead of the whole stat history:
     * the table grows by one row per arm per day and the widget is not cached,
     * so hydrating every day on every render has no upper bound.
     *
     * @param  array<int, string>  $variants
     * @return array<string, array<string, mixed>>
     */
    private function cumulativeTotals(string $experiment, array $variants): array
    {
        return DailyGuestExperimentStat::query()
            ->where('experiment', $experiment)
            ->whereIn('variant', $variants)
            ->groupBy('variant')
            ->selectRaw(implode(', ', [
                'variant',
                'SUM(play_page_views) as page_views',
                'SUM(round_starts) as round_starts',
                'SUM(limit_reached) as limit_reached',
                'SUM(refusals) as refusals',
                'SUM(modal_delivered) as modal_delivered',
                'SUM(gate_clicks_google) as gate_clicks_google',
                'SUM(gate_clicks_register) as gate_clicks_register',
                'SUM(gate_clicks_login) as gate_clicks_login',
                'SUM(registrations) as registrations',
                'SUM(CASE WHEN stat_date >= ? THEN registrations_exposed ELSE 0 END) as registrations_exposed',
                'SUM(CASE WHEN returned_next_day IS NULL THEN 0 ELSE guests_count END) as return_denominator',
                'SUM(COALESCE(returned_next_day, 0)) as returned_total',
                'COUNT(returned_next_day) as return_days',
                'MIN(stat_date) as first_day',
            ]), [GuestPlayExperiment::COUNTING_RULE_FROM])
            ->toBase()
            ->get()
            ->mapWithKeys(fn (object $row): array => [(string) $row->variant => (array) $row])
            ->all();
    }

    /**
     * Daily counters are additive; HLL guest/exposed fields are already
     * cumulative in the latest folded row. Keeping those two concepts separate
     * prevents the dashboard from labelling one day's counters as a cumulative
     * experiment result.
     *
     * @param  array<string, mixed>  $totals
     * @return array<string,mixed>
     */
    private function cumulativeRow(DailyGuestExperimentStat $latest, array $totals): array
    {
        $row = $this->row($latest);

        foreach (self::CUMULATIVE_SUMS as $column) {
            $row[$column] = (int) ($totals[$column] ?? 0);
        }

        $returned = (int) ($totals['returned_total'] ?? 0);
        $returnDenominator = (int) ($totals['return_denominator'] ?? 0);

        $row['guests'] = $row['cumulative_guests'];
        $row['rounds_per_guest'] = $row['cumulative_guests'] > 0
            ? $row['round_starts'] / $row['cumulative_guests']
            : null;
        $row['returned_next_day'] = (int) ($totals['return_days'] ?? 0) > 0 ? $returned : null;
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
