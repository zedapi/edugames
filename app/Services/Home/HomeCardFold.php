<?php

namespace App\Services\Home;

use Carbon\CarbonImmutable;
use Illuminate\Contracts\Cache\LockProvider;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

/**
 * @phpstan-type Row array{variant: string, gate_variant: string, locale: string, metric: string, dimension: string, value: int}
 */
class HomeCardFold
{
    public const TABLE = 'daily_home_card_stats';

    public const FOLDED_THROUGH = 'folded_through';

    public const CUT = 'cut';

    public const RUN = 'run';

    public const INCOMPLETE = 'incomplete';

    public const STATE_METRICS = [self::FOLDED_THROUGH, self::CUT, self::RUN, self::INCOMPLETE];

    private const DAYS = 14;

    private const BATCH = 500;

    private const IDENTITY = ['stat_date', 'experiment', 'variant', 'gate_variant', 'locale', 'metric', 'dimension'];

    public function __construct(
        private readonly HomeCardExperiment $experiment,
        private readonly HomeCardStore $store,
    ) {}

    public function run(): int
    {
        $store = Cache::store((string) config('games.stats.store', config('cache.default')))->getStore();

        if (! $store instanceof LockProvider) {
            throw new RuntimeException('home_cards.fold_without_lock');
        }

        try {
            return $store->lock('analytics:flush:home-cards', max(120, (int) config('games.stats.lock_seconds', 120)))
                ->block(5, fn (): int => $this->fold());
        } catch (LockTimeoutException) {
            Log::warning('home_cards.fold_lock_timeout');

            return 0;
        }
    }

    private function fold(): int
    {
        $yesterday = CarbonImmutable::yesterday();
        $written = 0;

        try {
            $experiments = $this->store->experiments();
        } catch (HomeCardStoreUnavailable $exception) {
            $this->store->reportFailure($exception, 'fold_unavailable');

            return 0;
        }

        foreach ($experiments as $experiment) {
            for ($offset = 0; $offset < self::DAYS; $offset++) {
                try {
                    $written += $this->foldDay($experiment, $yesterday->subDays($offset), $yesterday->format(HomeCardContext::DAY_FORMAT));
                } catch (HomeCardStoreUnavailable $exception) {
                    $this->store->reportFailure($exception, 'fold_unavailable');
                } catch (Throwable $exception) {
                    $this->store->reportFailure($exception, 'fold_failed');
                }
            }
        }

        return $written;
    }

    private function foldDay(string $experiment, CarbonImmutable $date, string $yesterday): int
    {
        $snapshot = $this->store->snapshot($experiment, $date->format(HomeCardContext::DAY_FORMAT));

        return DB::transaction(function () use ($experiment, $date, $yesterday, $snapshot): int {
            [$stored, $state, $runs] = $this->storedDay($experiment, $date);

            if ($snapshot === null && $stored === [] && $state === [] && $runs === []) {
                return 0;
            }

            $rows = [
                ...$this->counterRows($snapshot['counters'] ?? [], $stored),
                ...$this->stateRows($experiment, $date, $yesterday, $snapshot, $stored, $state, $runs),
            ];
            $now = now();

            foreach (array_chunk($rows, self::BATCH) as $batch) {
                DB::table(self::TABLE)->upsert(
                    array_map(fn (array $row): array => [
                        'stat_date' => $date->toDateString(),
                        'experiment' => $experiment,
                        ...$row,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ], $batch),
                    self::IDENTITY,
                    ['value', 'updated_at'],
                );
            }

            return count($rows);
        });
    }

    /**
     * @return array{0: array<string, int>, 1: array<string, int>, 2: list<string>}
     */
    private function storedDay(string $experiment, CarbonImmutable $date): array
    {
        $counters = [];
        $state = [];
        $runs = [];

        foreach (DB::table(self::TABLE)->where('stat_date', $date->toDateString())->where('experiment', $experiment)->get() as $row) {
            if ($row->metric === self::RUN) {
                $runs[] = substr((string) $row->dimension, strlen(self::RUN.':'));
            } elseif (in_array($row->metric, self::STATE_METRICS, true)) {
                $state[(string) $row->metric] = (int) $row->value;
            } else {
                $counters[implode('|', [$row->variant, $row->gate_variant, $row->locale, $row->metric, $row->dimension])] = (int) $row->value;
            }
        }

        return [$counters, $state, $runs];
    }

    /**
     * @param  array<string, int>  $live
     * @param  array<string, int>  $stored
     * @return list<Row>
     */
    private function counterRows(array $live, array $stored): array
    {
        $rows = [];

        foreach ($live as $field => $value) {
            [$variant, $gate, $locale, $metric, $dimension] = explode('|', $field, 5);
            $rows[] = $this->row($metric, max($value, $stored[$field] ?? 0), $dimension, $variant, $gate, $locale);
        }

        return $rows;
    }

    /**
     * @param  array{counters: array<string, int>, counted_in: string|null, run: string|null, limited: bool}|null  $snapshot
     * @param  array<string, int>  $stored
     * @param  array<string, int>  $state
     * @param  list<string>  $runs
     * @return list<Row>
     */
    private function stateRows(
        string $experiment,
        CarbonImmutable $date,
        string $yesterday,
        ?array $snapshot,
        array $stored,
        array $state,
        array $runs,
    ): array {
        $isOpen = ($state[self::FOLDED_THROUGH] ?? 0) < (int) $date->addDays(HomeCardEvents::WINDOW_DAYS)->format(HomeCardContext::DAY_FORMAT);
        $isCurrent = $this->experiment->enabled() && $this->experiment->id() === $experiment;
        $isIncomplete = $snapshot === null ? $isOpen : $this->lostCounters($snapshot, $stored, $runs);

        return [
            ...($isCurrent ? [$this->row(self::FOLDED_THROUGH, max((int) $yesterday, $state[self::FOLDED_THROUGH] ?? 0))] : []),
            $this->row(self::CUT, max($state[self::CUT] ?? 0, (int) (! $isCurrent && $isOpen))),
            $this->row(self::INCOMPLETE, max($state[self::INCOMPLETE] ?? 0, (int) $isIncomplete)),
            ...(($snapshot['counted_in'] ?? null) !== null ? [$this->row(self::RUN, 1, self::RUN.':'.$snapshot['counted_in'])] : []),
        ];
    }

    /**
     * @param  array{counters: array<string, int>, counted_in: string|null, run: string|null, limited: bool}  $snapshot
     * @param  array<string, int>  $stored
     * @param  list<string>  $runs
     */
    private function lostCounters(array $snapshot, array $stored, array $runs): bool
    {
        if ($snapshot['limited'] || $snapshot['run'] === null || $snapshot['counted_in'] !== $snapshot['run'] || array_diff($runs, [$snapshot['run']]) !== []) {
            return true;
        }

        foreach ($stored as $field => $value) {
            if (($snapshot['counters'][$field] ?? 0) < $value) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return Row
     */
    private function row(string $metric, int $value, string $dimension = '', string $variant = '', string $gate = '', string $locale = ''): array
    {
        return [
            'variant' => $variant,
            'gate_variant' => $gate,
            'locale' => $locale,
            'metric' => $metric,
            'dimension' => $dimension,
            'value' => $value,
        ];
    }
}
