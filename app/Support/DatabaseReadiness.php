<?php

namespace App\Support;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Schema;

class DatabaseReadiness
{
    public static function table(string $table, ?string $configKey = null): bool
    {
        $configured = self::configured($configKey);

        if ($configured !== null) {
            return $configured;
        }

        return self::remember(
            'table:'.$table,
            static fn (): bool => Schema::hasTable($table),
        );
    }

    /**
     * @param  array<int, string>  $tables
     */
    public static function tables(array $tables, ?string $configKey = null): bool
    {
        $configured = self::configured($configKey);

        if ($configured !== null) {
            return $configured;
        }

        $tables = array_values(array_filter(array_map(
            static fn (mixed $table): string => trim((string) $table),
            $tables,
        )));

        if ($tables === []) {
            return false;
        }

        return self::remember(
            'tables:'.sha1(json_encode($tables)),
            static function () use ($tables): bool {
                foreach ($tables as $table) {
                    if (! Schema::hasTable($table)) {
                        return false;
                    }
                }

                return true;
            },
        );
    }

    private static function configured(?string $configKey): ?bool
    {
        if ($configKey === null || $configKey === '') {
            return null;
        }

        $value = config('edugames.readiness.'.$configKey);

        return is_bool($value) ? $value : null;
    }

    private static function remember(string $key, callable $callback): bool
    {
        if (app()->runningUnitTests()) {
            return (bool) $callback();
        }

        return (bool) Cache::rememberForever(
            'db-readiness:v1:'.$key,
            static fn (): bool => (bool) $callback(),
        );
    }
}
