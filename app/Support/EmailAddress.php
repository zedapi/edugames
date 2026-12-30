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

    public static function mask(string $address): string
    {
        [$local, $domain] = array_pad(explode('@', $address, 2), 2, '');

        if ($local === '' || $domain === '') {
            return '';
        }

        return mb_substr($local, 0, 1).str_repeat('*', max(1, mb_strlen($local) - 1)).'@'.$domain;
    }
}
