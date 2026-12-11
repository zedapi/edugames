<?php

namespace App\Services\Search;

use Illuminate\Database\QueryException;

final class FullTextAvailability
{
    /**
     * 1064 is a boolean-mode string the parser refused. 1191 is
     * `ER_FT_MATCHING_KEY_NOT_FOUND`: the column has no FULLTEXT index — the state a
     * reader switched on ahead of its migration would be in. Both readers degrade to
     * LIKE rather than answering 500, so both classify the failure here.
     */
    public static function rejected(QueryException $exception): bool
    {
        return (($exception->errorInfo[0] ?? null) === '42000' && (int) ($exception->errorInfo[1] ?? 0) === 1064)
            || (int) ($exception->errorInfo[1] ?? 0) === 1191;
    }
}
