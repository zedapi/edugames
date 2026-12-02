<?php

namespace App\Support;

use Illuminate\Support\Facades\Context;
use Illuminate\Support\Str;

/**
 * One correlation identifier per request, shared by every audit trail that request
 * writes and by the application log lines it emits, because `Context` is attached to
 * both. Read-or-create lives here rather than in each trail: two copies of it would
 * drift into two identifiers for one request.
 */
final class RequestId
{
    public const CONTEXT_KEY = 'audit.request_id';

    public static function current(): ?string
    {
        if (! Context::has(self::CONTEXT_KEY)) {
            Context::add(self::CONTEXT_KEY, (string) Str::uuid());
        }

        $requestId = Context::get(self::CONTEXT_KEY);

        return is_string($requestId) ? $requestId : null;
    }
}
