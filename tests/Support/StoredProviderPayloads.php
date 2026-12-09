<?php

namespace Tests\Support;

use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/**
 * A leak guard has to read what a column holds, not what the application chose to encrypt
 * on the way in, or encrypting a column silently turns the guard green.
 */
class StoredProviderPayloads
{
    /**
     * @param  iterable<int, string>  $tables
     */
    public static function haystack(iterable $tables): string
    {
        $encoded = [];

        foreach ($tables as $table) {
            $encoded[] = (string) json_encode(array_map(
                static fn (object $row): object => self::readable($row),
                DB::table($table)->get()->all(),
            ));
        }

        return str_replace(['\\/', '\\\\/'], '/', implode("\n", $encoded));
    }

    /**
     * @return array<int, string>
     */
    public static function sqliteTables(): array
    {
        return array_values(array_filter(
            array_map(
                static fn (object $row): string => (string) $row->name,
                DB::select("select name from sqlite_master where type = 'table'"),
            ),
            static fn (string $name): bool => ! str_starts_with($name, 'sqlite_'),
        ));
    }

    public static function column(string $table, string $column = 'payload'): string
    {
        return DB::table($table)
            ->pluck($column)
            ->map(static fn (mixed $value): string => is_string($value) ? self::plaintext($value) : (string) $value)
            ->implode("\n");
    }

    private static function readable(object $row): object
    {
        $readable = (object) [];

        foreach (get_object_vars($row) as $key => $value) {
            $readable->{$key} = is_string($value) ? self::plaintext($value) : $value;
        }

        return $readable;
    }

    private static function plaintext(string $value): string
    {
        try {
            return Crypt::decryptString($value);
        } catch (DecryptException) {
            return $value;
        }
    }
}
