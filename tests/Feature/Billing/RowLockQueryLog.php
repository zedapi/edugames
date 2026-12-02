<?php

namespace Tests\Feature\Billing;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\Query\Builder;
use Illuminate\Database\Query\Grammars\SQLiteGrammar;
use Illuminate\Support\Facades\DB;

/**
 * SQLite compiles `lockForUpdate()` to nothing, so its query log cannot show which reads
 * took a row lock or in what order — the two facts a MySQL deadlock is judged by. This
 * grammar prints the lock as a comment SQLite accepts, so the compiled statement order
 * carries the lock order. The locks themselves are still never held on SQLite.
 */
final class RowLockQueryLog
{
    public const MARKER = '/* for update */';

    /**
     * @return array<int, string> every statement executed while `$run` ran, in order
     */
    public static function capture(callable $run): array
    {
        $connection = DB::connection();
        $connection->setQueryGrammar(new class($connection) extends SQLiteGrammar
        {
            protected function compileLock(Builder $query, $value): string
            {
                return $value === true ? RowLockQueryLog::MARKER : '';
            }
        });

        $statements = [];
        DB::listen(function (QueryExecuted $query) use (&$statements): void {
            $statements[] = $query->sql;
        });

        $run();

        return $statements;
    }

    /**
     * @param  array<int, string>  $statements
     * @return array<int, string> the locked reads only, keyed by their position in `$statements`
     */
    public static function locked(array $statements): array
    {
        return array_filter($statements, fn (string $sql): bool => str_contains($sql, self::MARKER));
    }
}
