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
     * @return array{experiment:string,days:array<int,array<string,mixed>>,cumulative:array<int,array<string,mixed>>,tests:array<string,array<string,mixed>>}|null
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
                return ['experiment' => '', 'days' => [], 'cumulative' => [], 'tests' => []];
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
                $row = DailyGuestExperimentStat::query()
                    ->where('experiment', $experiment)
                    ->where('variant', $variant)
                    ->orderByDesc('stat_date')
                    ->first();

                if ($row !== null) {
                    $cumulative[] = $this->row($row);
                }
            }

            $control = collect($cumulative)->firstWhere('variant', GuestPlayExperiment::CONTROL);
            $tests = [];

            foreach ([GuestPlayExperiment::SOFT, GuestPlayExperiment::HARD] as $variant) {
                $treatment = collect($cumulative)->firstWhere('variant', $variant);
                $tests[$variant] = $this->zTest($treatment, $control);
            }

            return compact('experiment', 'days', 'cumulative', 'tests');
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
            'registrations_per_exposed' => $row->cumulative_exposed_count > 0
                ? $row->registrations / $row->cumulative_exposed_count
                : null,
            'returned_next_day' => $row->returned_next_day === null ? null : (int) $row->returned_next_day,
        ];
    }

    /** @return array{rate:?float,p_value:?float,threshold:float} */
    private function zTest(?array $treatment, ?array $control): array
    {
        $threshold = (float) config('edugames.guest_round_quota.experiment.registration_threshold', 0.05);

        if ($treatment === null || $control === null || $treatment['cumulative_exposed'] < 1 || $control['cumulative_exposed'] < 1) {
            return ['rate' => null, 'p_value' => null, 'threshold' => $threshold];
        }

        $treatmentRate = $treatment['registrations'] / $treatment['cumulative_exposed'];
        $controlRate = $control['registrations'] / $control['cumulative_exposed'];
        $pooled = ($treatment['registrations'] + $control['registrations'])
            / ($treatment['cumulative_exposed'] + $control['cumulative_exposed']);
        $standardError = sqrt(max(0.0, $pooled * (1 - $pooled) * (
            1 / $treatment['cumulative_exposed'] + 1 / $control['cumulative_exposed']
        )));

        if ($standardError <= 0.0) {
            return ['rate' => $treatmentRate, 'p_value' => null, 'threshold' => $threshold];
        }

        $z = ($treatmentRate - $controlRate) / $standardError;
        $tail = $this->normalTail(abs($z));

        return ['rate' => $treatmentRate, 'p_value' => min(1.0, 2 * $tail), 'threshold' => $threshold];
    }

    private function normalTail(float $value): float
    {
        $t = 1 / (1 + 0.2316419 * $value);
        $density = 0.3989422804014327 * exp(-0.5 * $value * $value);

        return $density * $t * (0.319381530 + $t * (-0.356563782 + $t * (1.781477937 + $t * (-1.821255978 + $t * 1.330274429))));
    }

    public function formatCount(int $value): string
    {
        return number_format($value, 0, '.', ' ');
    }

    public function formatPercent(?float $value): string
    {
        return $value === null ? '—' : number_format($value * 100, 2, '.', '').'%';
    }

    public function formatPValue(?float $value): string
    {
        return $value === null ? '—' : number_format($value, 4, '.', '');
    }
}
