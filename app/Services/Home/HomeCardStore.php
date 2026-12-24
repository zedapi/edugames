<?php

namespace App\Services\Home;

use App\Support\SafeExternalFailure;
use Closure;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Throwable;

/**
 * @phpstan-type Cohort array{group: string, gate: string, language: string, day: string, counted: array<string, true>}
 * @phpstan-type Step array{marker: string|null, field: string, day: string, counters: list<string>, opened_by?: string}
 */
class HomeCardStore
{
    public const RUN_FIELD = '__run';

    public const LIMITED_FIELD = '__limited';

    public const KEYS_PER_BROWSER = 300;

    private const EXPERIMENTS_KEY = 'home-cards:experiments';

    private const DAY_SECONDS = 86400;

    private const RUN_TTL_SECONDS = self::DAY_SECONDS * 120;

    private const COHORT_TTL_SECONDS = self::DAY_SECONDS * 90;

    private const MARKER_TTL_SECONDS = self::DAY_SECONDS * 3;

    private const COUNT_TTL_SECONDS = self::DAY_SECONDS * 16;

    private const LIMITS_TTL_SECONDS = self::DAY_SECONDS * 2;

    private const FAILURE_LOG_TTL_SECONDS = 3600;

    private const COHORT_FIELDS = ['group' => 'g', 'gate' => 'q', 'language' => 'l', 'day' => 'd'];

    private const JOIN_SCRIPT = <<<'LUA'
        if redis.call('HEXISTS', KEYS[1], 'd') == 0 then
            if tonumber(redis.call('HGET', KEYS[3], 'cohorts') or 0) >= tonumber(ARGV[8]) then
                return {}
            end

            redis.call('HINCRBY', KEYS[3], 'cohorts', 1)
            redis.call('EXPIRE', KEYS[3], ARGV[9])
            redis.call('SET', KEYS[2], ARGV[1], 'EX', ARGV[2], 'NX')
            redis.call('HSET', KEYS[1], 'g', ARGV[4], 'q', ARGV[5], 'l', ARGV[6], 'd', ARGV[7])
            redis.call('EXPIRE', KEYS[1], ARGV[3])
        end

        return redis.call('HGETALL', KEYS[1])
        LUA;

    private const COUNT_SCRIPT = <<<'LUA'
        local plan = cjson.decode(ARGV[3])

        for i, key in ipairs(KEYS) do
            local kind = redis.call('TYPE', key).ok

            if kind ~= 'none' and kind ~= plan.keys[i].kind then
                return redis.error_reply('WRONGTYPE home-cards')
            end
        end

        redis.call('SET', KEYS[1], ARGV[1], 'EX', plan.keys[1].ttl, 'NX')
        redis.call('EXPIRE', KEYS[1], plan.keys[1].ttl)
        redis.call('SADD', KEYS[2], ARGV[2])

        local run = redis.call('GET', KEYS[1])
        local skipped = 0
        local limited = 0

        local function lose(day)
            redis.call('HSETNX', KEYS[day], '__limited', 1)
            limited = 1
        end

        local function mayCount(step)
            if step.marker == 0 or not plan.keys[step.marker].limited then
                return true
            end

            if step.opened_by and redis.call('HEXISTS', KEYS[step.marker], step.opened_by) == 1 then
                return true
            end

            if not step.opened_by and redis.call('EXISTS', KEYS[step.marker]) == 1 then
                return true
            end

            if tonumber(redis.call('HGET', KEYS[3], plan.browser) or 0) >= plan.limits.browser then
                return false
            end

            if tonumber(redis.call('HGET', KEYS[3], 'keys') or 0) >= plan.limits.experiment then
                lose(step.day)

                return false
            end

            redis.call('HINCRBY', KEYS[3], plan.browser, 1)
            redis.call('HINCRBY', KEYS[3], 'keys', 1)

            return true
        end

        for _, index in ipairs(plan.days) do
            redis.call('HSETNX', KEYS[index], '__run', run)
        end

        for _, step in ipairs(plan.steps) do
            if not mayCount(step) then
                skipped = skipped + 1
            elseif step.marker == 0 or redis.call('HSETNX', KEYS[step.marker], step.field, 1) == 1 then
                for _, counter in ipairs(step.counters) do
                    redis.call('HINCRBY', KEYS[step.day], counter, 1)
                end
            end
        end

        if plan.join_refused then
            skipped = skipped + 1
            lose(plan.today)
        end

        if skipped > 0 then
            redis.call('HSETNX', KEYS[plan.today], '__run', run)
            redis.call('HINCRBY', KEYS[plan.today], '|||events_over_limit|', skipped)
        end

        for i = 3, #KEYS do
            if redis.call('TTL', KEYS[i]) == -1 then
                redis.call('EXPIRE', KEYS[i], plan.keys[i].ttl)
            end
        end

        return {limited}
        LUA;

    private const SNAPSHOT_SCRIPT = <<<'LUA'
        return {redis.call('HGETALL', KEYS[1]), redis.call('GET', KEYS[2])}
        LUA;

    public function __construct(private readonly HomeCardExperiment $experiment) {}

    /**
     * @return Cohort|null
     */
    public function cohort(string $browser): ?array
    {
        return $this->guarded(function () use ($browser): ?array {
            $record = Redis::hGetAll($this->key('cohort:'.$browser));

            if (! is_array($record)) {
                throw new HomeCardStoreUnavailable('home_cards.cohort_unreadable');
            }

            return $this->cohortFrom($record);
        });
    }

    /**
     * @return Cohort|null
     */
    public function join(string $browser, string $group, string $gate, string $language, string $day): ?array
    {
        return $this->guarded(function () use ($browser, $group, $gate, $language, $day): ?array {
            $answer = $this->script(
                self::JOIN_SCRIPT,
                [$this->key('cohort:'.$browser), $this->key('run'), $this->key('limits:'.$day)],
                [
                    $this->newRunNumber(), self::RUN_TTL_SECONDS, self::COHORT_TTL_SECONDS, $group, $gate, $language, $day,
                    (int) config('home.cards.limits.cohorts_per_day'), self::LIMITS_TTL_SECONDS,
                ],
            );

            if ($answer === []) {
                return null;
            }

            $cohort = is_array($answer) ? $this->cohortFrom($this->pairs($answer)) : null;

            if ($cohort === null) {
                throw new HomeCardStoreUnavailable('home_cards.join_failed');
            }

            return $cohort;
        });
    }

    /**
     * @param  list<Step>  $steps
     */
    public function count(array $steps, string $today, string $browser = '', bool $joinRefused = false): void
    {
        $this->guarded(function () use ($steps, $today, $browser, $joinRefused): void {
            $keys = [
                $this->key('run') => ['kind' => 'string', 'ttl' => self::RUN_TTL_SECONDS],
                self::EXPERIMENTS_KEY => ['kind' => 'set', 'ttl' => 0],
                $this->key('limits:'.$today) => ['kind' => 'hash', 'ttl' => self::LIMITS_TTL_SECONDS],
                $this->key('count:'.$today) => ['kind' => 'hash', 'ttl' => self::COUNT_TTL_SECONDS],
            ];
            $days = [];

            foreach ($steps as $step) {
                $days[$this->key('count:'.$step['day'])] = true;
                $keys[$this->key('count:'.$step['day'])] = ['kind' => 'hash', 'ttl' => self::COUNT_TTL_SECONDS];

                if ($step['marker'] !== null) {
                    $isCohort = str_starts_with($step['marker'], 'cohort:');
                    $keys[$this->key($step['marker'])] = [
                        'kind' => 'hash',
                        'ttl' => $isCohort ? self::COHORT_TTL_SECONDS : self::MARKER_TTL_SECONDS,
                        'limited' => ! $isCohort,
                    ];
                }
            }

            $index = array_flip(array_keys($keys));
            $plan = [
                'keys' => array_values($keys),
                'today' => $index[$this->key('count:'.$today)] + 1,
                'browser' => 'browser:'.$browser,
                'join_refused' => $joinRefused,
                'limits' => [
                    'browser' => self::KEYS_PER_BROWSER,
                    'experiment' => (int) config('home.cards.limits.keys_per_day'),
                ],
                'days' => array_map(fn (string $key): int => $index[$key] + 1, array_keys($days)),
                'steps' => array_map(fn (array $step): array => [
                    'marker' => $step['marker'] === null ? 0 : $index[$this->key($step['marker'])] + 1,
                    'field' => $step['field'],
                    'day' => $index[$this->key('count:'.$step['day'])] + 1,
                    'counters' => $step['counters'],
                    ...(isset($step['opened_by']) ? ['opened_by' => $step['opened_by']] : []),
                ], $steps),
            ];

            $answer = $this->script(
                self::COUNT_SCRIPT,
                array_keys($keys),
                [$this->newRunNumber(), $this->experiment->id(), json_encode($plan, JSON_THROW_ON_ERROR)],
            );

            if (! is_array($answer)) {
                throw new HomeCardStoreUnavailable('home_cards.count_failed');
            }

            if ((int) ($answer[0] ?? 0) === 1) {
                $this->warnOnce('limit_reached');
            }
        });
    }

    /**
     * @return list<string>
     */
    public function experiments(): array
    {
        return $this->guarded(function (): array {
            $ids = Redis::sMembers(self::EXPERIMENTS_KEY);

            if (! is_array($ids)) {
                throw new HomeCardStoreUnavailable('home_cards.experiments_unreadable');
            }

            return array_map(strval(...), $ids);
        });
    }

    /**
     * @return array{counters: array<string, int>, counted_in: string|null, run: string|null, limited: bool}|null
     */
    public function snapshot(string $experiment, string $day): ?array
    {
        return $this->guarded(function () use ($experiment, $day): ?array {
            $answer = $this->script(
                self::SNAPSHOT_SCRIPT,
                [$this->key('count:'.$day, $experiment), $this->key('run', $experiment)],
            );

            if (! is_array($answer) || ! is_array($answer[0] ?? null)) {
                throw new HomeCardStoreUnavailable('home_cards.snapshot_failed');
            }

            $fields = $this->pairs($answer[0]);

            if ($fields === []) {
                return null;
            }

            $countedIn = $fields[self::RUN_FIELD] ?? null;
            $limited = isset($fields[self::LIMITED_FIELD]);
            unset($fields[self::RUN_FIELD], $fields[self::LIMITED_FIELD]);

            return [
                'counters' => array_map(intval(...), $fields),
                'counted_in' => $countedIn,
                'run' => is_string($answer[1] ?? null) ? $answer[1] : null,
                'limited' => $limited,
            ];
        });
    }

    public function reportFailure(Throwable $exception, string $event): void
    {
        $this->warnOnce($event, SafeExternalFailure::context($exception));
    }

    /**
     * @param  array<string, mixed>  $context
     */
    private function warnOnce(string $event, array $context = []): void
    {
        try {
            if (! Cache::add('home-cards:'.$event, true, self::FAILURE_LOG_TTL_SECONDS)) {
                return;
            }

            Log::warning('home_cards.'.$event, $context);
        } catch (Throwable) {
        }
    }

    /**
     * @param  list<string>  $keys
     * @param  list<string|int>  $arguments
     */
    private function script(string $script, array $keys, array $arguments = []): mixed
    {
        return Redis::command('eval', [$script, [...$keys, ...$arguments], count($keys)]);
    }

    /**
     * @template T
     *
     * @param  Closure(): T  $callback
     * @return T
     */
    private function guarded(Closure $callback): mixed
    {
        try {
            return $callback();
        } catch (HomeCardStoreUnavailable $exception) {
            throw $exception;
        } catch (Throwable $exception) {
            throw new HomeCardStoreUnavailable('home_cards.store_unreachable', previous: $exception);
        }
    }

    /**
     * @param  array<array-key, mixed>  $record
     * @return Cohort|null
     */
    private function cohortFrom(array $record): ?array
    {
        $cohort = [];

        foreach (self::COHORT_FIELDS as $name => $field) {
            if (! is_string($record[$field] ?? null) || $record[$field] === '') {
                return null;
            }

            $cohort[$name] = $record[$field];
        }

        return [...$cohort, 'counted' => array_fill_keys(array_keys(array_diff_key($record, array_flip(self::COHORT_FIELDS))), true)];
    }

    /**
     * @param  array<int, mixed>  $flat
     * @return array<string, string>
     */
    private function pairs(array $flat): array
    {
        $pairs = [];

        foreach (array_chunk($flat, 2) as [$field, $value]) {
            $pairs[(string) $field] = (string) $value;
        }

        return $pairs;
    }

    private function key(string $name, ?string $experiment = null): string
    {
        return 'home-cards:'.($experiment ?? $this->experiment->id()).':'.$name;
    }

    private function newRunNumber(): string
    {
        return bin2hex(random_bytes(8));
    }
}
