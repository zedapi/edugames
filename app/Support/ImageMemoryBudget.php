<?php

namespace App\Support;

final class ImageMemoryBudget
{
    private const ALLOCATOR_PAGE_BYTES = 4096;

    public static function decodeFits(int $width, int $height, int $binaryBytes): bool
    {
        if ($width <= 0 || $height <= 0) {
            return false;
        }

        $limit = self::parseMemoryLimit((string) ini_get('memory_limit'));

        if ($limit === null) {
            return true;
        }

        $needed = $height * (self::pageRounded(4 * $width) + self::pageRounded($width) + 8)
            + 4 * $width * $height
            + 2 * $binaryBytes;

        return memory_get_usage(true) + $needed < $limit;
    }

    public static function parseMemoryLimit(string $setting): ?int
    {
        $limit = @ini_parse_quantity($setting);

        return $limit > 0 ? $limit : null;
    }

    private static function pageRounded(int $bytes): int
    {
        return (int) ceil($bytes / self::ALLOCATOR_PAGE_BYTES) * self::ALLOCATOR_PAGE_BYTES;
    }
}
