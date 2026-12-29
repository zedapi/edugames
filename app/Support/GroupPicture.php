<?php

namespace App\Support;

class GroupPicture
{
    public const WIDTHS = [600, 900, 1200];

    public const GROUNDS_TAB = 'grounds';

    /** @return array<string, array{tab: string}> */
    public static function options(): array
    {
        return (array) config('games.grouping.pictures', []);
    }

    /** @return list<string> */
    public static function ids(): array
    {
        return array_map('strval', array_keys(self::options()));
    }

    public static function resolve(mixed $id): ?string
    {
        $id = is_string($id) ? trim($id) : '';

        return $id !== '' && array_key_exists($id, self::options()) ? $id : null;
    }

    public static function name(string $id): string
    {
        return (string) __(
            (self::options()[$id]['tab'] ?? null) === self::GROUNDS_TAB
                ? 'game_background.options.'.$id
                : 'grouping.pictures.names.'.$id,
        );
    }

    public static function path(string $id, int $width): string
    {
        return "grouping/{$id}-{$width}.webp";
    }

    public static function url(mixed $id, int $width = 900): string
    {
        $files = self::files($id);

        return $files[$width] ?? (array_values($files)[0] ?? '');
    }

    public static function srcset(mixed $id): string
    {
        $files = self::files($id);

        return implode(', ', array_map(
            static fn (string $url, int $width): string => "{$url} {$width}w",
            $files,
            array_keys($files),
        ));
    }

    /** @return array<string, array{name: string, url: string}> */
    public static function catalogue(): array
    {
        $catalogue = [];

        foreach (self::ids() as $id) {
            $catalogue[$id] = ['name' => self::name($id), 'url' => self::url($id, self::WIDTHS[0])];
        }

        return $catalogue;
    }

    /** @return array<string, list<string>> */
    public static function tabs(): array
    {
        $tabs = [];

        foreach (self::options() as $id => $option) {
            if (self::url($id) !== '') {
                $tabs[(string) $option['tab']][] = (string) $id;
            }
        }

        return $tabs;
    }

    /** @return array<int, string> */
    private static function files(mixed $id): array
    {
        $id = self::resolve($id);
        $files = [];

        foreach ($id === null ? [] : self::WIDTHS as $width) {
            $path = self::path($id, $width);

            if (is_file(public_path('assets/'.MediaAsset::resolve($path)))) {
                $files[$width] = MediaAsset::url($path);
            }
        }

        return $files;
    }
}
