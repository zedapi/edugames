<?php

namespace App\Exceptions;

use RuntimeException;

class LessonRefused extends RuntimeException
{
    public const ALREADY_PUBLISHED = 'already_published';

    public const NOT_PUBLISHED = 'not_published';

    public const CHANGED = 'changed';

    public const NOT_READY = 'not_ready';

    /**
     * @param  list<string>  $problems
     */
    public function __construct(public readonly string $reason, public readonly array $problems = [])
    {
        parent::__construct($reason);
    }
}
