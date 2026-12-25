<?php

namespace App\Support;

class EmailAddress
{
    public static function normalize(?string $address): string
    {
        return strtolower(trim((string) $address));
    }

    public static function matches(?string $stored, ?string $given): bool
    {
        return hash_equals(self::normalize($stored), self::normalize($given));
    }
}
