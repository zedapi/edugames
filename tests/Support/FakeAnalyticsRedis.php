<?php

namespace Tests\Support;

use ArrayObject;
use Closure;
use Illuminate\Support\Facades\Redis;
use RuntimeException;

final class FakeAnalyticsRedis
{
    /** @var array<string, array<string, int>> */
    public array $hashes = [];

    /** @var array<string, array<string, true>> */
    public array $sketches = [];

    /** @var array<string, array<string, true>> */
    public array $sets = [];

    /** @var array<string, string> */
    public array $strings = [];

    /** @var array<string, int> */
    public array $expires = [];

    /** @var list<string> */
    public array $commands = [];

    public int $pipelines = 0;

    /** @var list<array{0: string, 1: string, 2: string}> */
    private array $failures = [];

    public static function install(): self
    {
        $redis = new self;
        Redis::swap($redis);

        return $redis;
    }

    public function failOn(string $method, string $keyPrefix = '', string $message = 'Redis is down'): void
    {
        $this->failures[] = [$method, $keyPrefix, $message];
    }

    public function clearFailures(): void
    {
        $this->failures = [];
    }

    /**
     * @return array<int, mixed>
     */
    public function pipeline(Closure $commands): array
    {
        $this->guard('pipeline', '');
        $this->pipelines++;
        $replies = new ArrayObject;

        $commands(new class($this, $replies)
        {
            public function __construct(private readonly FakeAnalyticsRedis $redis, private readonly ArrayObject $replies) {}

            /**
             * A pipeline closure receives the raw phpredis object, not the
             * Laravel connection that translates predis-style flags.
             *
             * @param  array<int, mixed>  $arguments
             */
            public function __call(string $method, array $arguments): static
            {
                if (strtolower($method) === 'set' && array_key_exists(2, $arguments)) {
                    $option = $arguments[2];

                    if (is_string($option) && (! is_numeric($option) || (float) $option < 1)) {
                        throw new RuntimeException(sprintf(
                            'Redis::set(): string passed as EXPIRY is invalid (must be an int, float, or numeric string >= 1), got "%s"',
                            $option
                        ));
                    }

                    if (count($arguments) > 3) {
                        throw new RuntimeException('Redis::set(): expects at most 3 arguments, flags must be passed as an array');
                    }
                }

                $this->replies->append($this->redis->{$method}(...$arguments));

                return $this;
            }
        });

        return $replies->getArrayCopy();
    }

    public function hIncrBy(string $key, string $field, int $by): int
    {
        $this->guard('hIncrBy', $key);

        return $this->hashes[$key][$field] = ($this->hashes[$key][$field] ?? 0) + $by;
    }

    public function expire(string $key, int $seconds): bool
    {
        $this->guard('expire', $key);
        $this->commands[] = 'expire '.$key;
        $this->expires[$key] = $seconds;

        return true;
    }

    /**
     * @param  array<int, string>  $members
     */
    public function pfAdd(string $key, array $members): int
    {
        $this->guard('pfAdd', $key);
        $this->commands[] = 'pfadd '.$key;

        foreach ($members as $member) {
            $this->sketches[$key][$member] = true;
        }

        return 1;
    }

    /**
     * @param  string|array<int, string>  $key
     */
    public function pfCount(string|array $key, string ...$more): int
    {
        $keys = array_merge((array) $key, $more);
        $members = [];

        foreach ($keys as $one) {
            $this->guard('pfCount', $one);
            $members += $this->sketches[$one] ?? [];
        }

        return count($members);
    }

    /**
     * @param  array<int, string>  $members
     */
    /**
     * phpredis takes the members variadically, through the facade as well as
     * in a pipeline, and an array argument silently becomes the string
     * "Array" rather than its elements.
     */
    public function sAdd(string $key, mixed ...$members): int
    {
        $this->guard('sAdd', $key);
        $this->commands[] = 'sadd '.$key;
        $added = 0;

        foreach ($members as $member) {
            if (is_array($member)) {
                throw new RuntimeException('Redis::sAdd(): members are passed variadically, an array becomes the literal string "Array"');
            }

            if (! isset($this->sets[$key][(string) $member])) {
                $this->sets[$key][(string) $member] = true;
                $added++;
            }
        }

        return $added;
    }

    /**
     * @return list<string>
     */
    public function sMembers(string $key): array
    {
        $this->guard('sMembers', $key);

        return array_map('strval', array_keys($this->sets[$key] ?? []));
    }

    public function exists(string $key): int
    {
        $this->guard('exists', $key);

        return (int) (isset($this->sketches[$key]) || isset($this->hashes[$key]) || isset($this->sets[$key]) || isset($this->strings[$key]));
    }

    public function get(string $key): ?string
    {
        $this->guard('get', $key);

        return $this->strings[$key] ?? null;
    }

    public function set(string $key, string $value, mixed ...$options): bool
    {
        $this->guard('set', $key);
        $this->commands[] = 'set '.$key;

        if (in_array('NX', $this->setFlags($options), true) && isset($this->strings[$key])) {
            return false;
        }

        $this->strings[$key] = $value;

        return true;
    }

    /**
     * @param  array<int, mixed>  $options
     * @return list<string>
     */
    private function setFlags(array $options): array
    {
        $flags = [];

        foreach ($options as $option) {
            if (is_array($option)) {
                foreach ($option as $optionKey => $optionValue) {
                    $flags[] = strtoupper((string) (is_int($optionKey) ? $optionValue : $optionKey));
                }

                continue;
            }

            if (is_string($option)) {
                $flags[] = strtoupper($option);
            }
        }

        return $flags;
    }

    /**
     * @return array<string, string>
     */
    public function hGetAll(string $key): array
    {
        $this->guard('hGetAll', $key);

        return array_map('strval', $this->hashes[$key] ?? []);
    }

    /**
     * @param  array<int, string>  $fields
     * @return array<int, string|false>
     */
    public function hMget(string $key, array $fields): array
    {
        return array_map(fn (string $field): string|false => isset($this->hashes[$key][$field]) ? (string) $this->hashes[$key][$field] : false, $fields);
    }

    /**
     * @return list<string>
     */
    public function hKeys(string $key): array
    {
        $this->guard('hKeys', $key);

        return array_map('strval', array_keys($this->hashes[$key] ?? []));
    }

    public function hDel(string $key, string ...$fields): int
    {
        $this->guard('hDel', $key);
        $removed = 0;

        foreach ($fields as $field) {
            if (isset($this->hashes[$key][$field])) {
                unset($this->hashes[$key][$field]);
                $removed++;
            }
        }

        return $removed;
    }

    public function forget(string $key): void
    {
        unset($this->hashes[$key]);
    }

    private function guard(string $method, string $key): void
    {
        foreach ($this->failures as [$failing, $prefix, $message]) {
            if ($failing === $method && str_starts_with($key, $prefix)) {
                throw new RuntimeException($message);
            }
        }
    }
}
