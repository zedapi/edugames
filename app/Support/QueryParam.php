<?php

namespace App\Support;

use Illuminate\Http\Request;

final class QueryParam
{
    public static function string(Request $request, string $key, string $default = ''): string
    {
        $value = $request->query($key);

        return is_string($value) ? $value : $default;
    }

    public static function int(Request $request, string $key, int $default = 0): int
    {
        $value = trim(self::string($request, $key));

        return $value !== '' && ctype_digit($value) && strlen($value) <= 18 ? (int) $value : $default;
    }

    public static function nullable(Request $request, string $key): ?string
    {
        $value = $request->query($key);

        return is_string($value) ? $value : null;
    }
}
