<?php

namespace App\Support;

class UserPublicId
{
    public static function fromInternalId(int|string|null $id): string
    {
        $numericId = max(0, (int) $id);

        return (string) (100000 + $numericId);
    }
}
