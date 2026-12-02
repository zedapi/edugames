<?php

namespace App\Support;

final class DemoImage
{
    public const WIDTH = 1280;

    public const HEIGHT = 720;

    public const HOME_SIZES = '(min-width: 768px) 33vw, (min-width: 640px) 50vw, 100vw';

    public const HUB_SIZES = '(min-width: 1536px) 25vw, (min-width: 1024px) 33vw, (min-width: 640px) 50vw, 100vw';

    private const LOCAL_SMALL_WIDTH = 800;

    /**
     * @param  array<string, mixed>  $demo
     * @return array{src: string, srcset: string, sizes: string, width: int, height: int}|null
     */
    public static function for(array $demo, string $sizes = self::HUB_SIZES): ?array
    {
        $image = ltrim(trim((string) ($demo['image'] ?? '')), '/');

        if ($image === '') {
            return null;
        }

        return self::fromCdn((string) ($demo['slug'] ?? ''), $sizes)
            ?? self::fromLocalWebp($image, $sizes)
            ?? self::shape(asset($image), '', $sizes);
    }

    /**
     * @return array{src: string, srcset: string, sizes: string, width: int, height: int}|null
     */
    private static function fromCdn(string $slug, string $sizes): ?array
    {
        if ($slug === '') {
            return null;
        }

        $entry = config('edugames.games.tug_of_war.demo_images.'.$slug);

        if (! is_array($entry)) {
            return null;
        }

        $small = MediaAssetUrl::sanitizeCdnUrl($entry['small'] ?? null);
        $medium = MediaAssetUrl::sanitizeCdnUrl($entry['medium'] ?? null);

        if ($small === null || $medium === null || ! MediaAssetUrl::isSrcsetSafe($small) || ! MediaAssetUrl::isSrcsetSafe($medium)) {
            return null;
        }

        return self::shape($small, $small.' 640w, '.$medium.' '.self::WIDTH.'w', $sizes);
    }

    /**
     * @return array{src: string, srcset: string, sizes: string, width: int, height: int}|null
     */
    private static function fromLocalWebp(string $image, string $sizes): ?array
    {
        $base = preg_replace('/\.(png|jpe?g)$/i', '', $image);

        if (! is_string($base) || $base === $image || ! is_file(public_path($base.'.webp'))) {
            return null;
        }

        $small = asset($base.'.webp');
        $srcset = $small.' '.self::LOCAL_SMALL_WIDTH.'w';

        if (is_file(public_path($base.'-'.self::WIDTH.'.webp'))) {
            $srcset .= ', '.asset($base.'-'.self::WIDTH.'.webp').' '.self::WIDTH.'w';
        }

        return self::shape($small, $srcset, $sizes);
    }

    /**
     * @return array{src: string, srcset: string, sizes: string, width: int, height: int}
     */
    private static function shape(string $src, string $srcset, string $sizes): array
    {
        return [
            'src' => $src,
            'srcset' => $srcset,
            'sizes' => $sizes,
            'width' => self::WIDTH,
            'height' => self::HEIGHT,
        ];
    }
}
