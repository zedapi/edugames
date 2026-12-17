<?php

namespace App\Services\Chess;

use App\Support\UserPublicId;

final class ChessIdentity
{
    public static function pid(int|string|null $userId): string
    {
        return UserPublicId::fromInternalId($userId);
    }

    public static function handle(int $userId, ?string $username): string
    {
        $username = trim((string) $username);

        return $username !== '' ? $username : 'user-'.self::pid($userId);
    }

    public static function userIdFromPid(string $pid): ?int
    {
        if (preg_match('/^[1-9][0-9]{5,17}$/', $pid) !== 1) {
            return null;
        }

        $id = (int) $pid - 100000;

        return $id >= 1 ? $id : null;
    }
}
