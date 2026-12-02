<?php

namespace App\Support;

final class PlaceholderEmail
{
    public const DOMAIN = 'users.edugames.invalid';

    public static function isPlaceholder(?string $email): bool
    {
        return str_ends_with(self::normalize($email), '@'.self::DOMAIN);
    }

    public static function isUndeliverable(?string $email): bool
    {
        return str_ends_with(self::normalize($email), '.invalid');
    }

    private static function normalize(?string $email): string
    {
        return strtolower(trim((string) $email));
    }
}
