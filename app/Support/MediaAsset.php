<?php

namespace App\Support;

class MediaAsset
{
    /** @var array<string, string>|null */
    private static ?array $manifest = null;

    public static function url(string $path): string
    {
        return asset('assets/'.self::resolve($path));
    }

    public static function file(string $path): string
    {
        return basename(self::resolve($path));
    }

    public static function resolve(string $path): string
    {
        $manifest = self::$manifest ??= self::read();

        return $manifest[$path] ?? $path;
    }

    public static function forget(): void
    {
        self::$manifest = null;
    }

    /** @return array<string, string> */
    private static function read(): array
    {
        $path = public_path('assets/media-manifest.json');

        if (! is_file($path)) {
            return [];
        }

        $decoded = json_decode((string) file_get_contents($path), true);

        if (! is_array($decoded)) {
            return [];
        }

        return array_filter(
            $decoded,
            static fn ($hashed, $source) => is_string($source) && is_string($hashed),
            ARRAY_FILTER_USE_BOTH,
        );
    }
}
