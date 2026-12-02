<?php

namespace Tests\Support;

use Phar;
use PharData;

/**
 * Builds the smallest structurally valid MaxMind DB file (one empty search
 * tree node plus a metadata section) so the GeoIP updater can be exercised
 * end to end without shipping a real multi-megabyte database fixture.
 */
final class MmdbFixture
{
    private const METADATA_MARKER = "\xAB\xCD\xEFMaxMind.com";

    public static function database(string $databaseType = 'GeoLite2-City', int $buildEpoch = 1753000000): string
    {
        $searchTree = "\x00\x00\x01\x00\x00\x01";
        $dataSection = str_repeat("\x00", 16);

        return $searchTree.$dataSection.self::METADATA_MARKER.self::map([
            'binary_format_major_version' => self::uint(5, 2),
            'binary_format_minor_version' => self::uint(5, 0),
            'build_epoch' => self::extendedUint(9, $buildEpoch),
            'database_type' => self::string($databaseType),
            'description' => self::map(['en' => self::string('Test fixture')]),
            'ip_version' => self::uint(5, 6),
            'languages' => self::arrayOf([self::string('en')]),
            'node_count' => self::uint(6, 1),
            'record_size' => self::uint(5, 24),
        ]);
    }

    public static function archive(string $directory, string $edition = 'GeoLite2-City', ?string $database = null): string
    {
        $tarPath = $directory.DIRECTORY_SEPARATOR.$edition.'.tar';

        foreach ([$tarPath, $tarPath.'.gz'] as $stalePath) {
            if (is_file($stalePath)) {
                unlink($stalePath);
            }
        }

        $tar = new PharData($tarPath);
        $tar->addFromString($edition.'_20260721/COPYRIGHT.txt', random_bytes(4096));
        $tar->addFromString($edition.'_20260721/'.$edition.'.mmdb', $database ?? self::database($edition));
        $tar->compress(Phar::GZ);
        unset($tar);

        return (string) file_get_contents($tarPath.'.gz');
    }

    /**
     * @param  array<string, string>  $pairs
     */
    private static function map(array $pairs): string
    {
        $encoded = self::control(7, count($pairs));

        foreach ($pairs as $key => $value) {
            $encoded .= self::string((string) $key).$value;
        }

        return $encoded;
    }

    /**
     * @param  array<int, string>  $items
     */
    private static function arrayOf(array $items): string
    {
        return self::control(0, count($items)).chr(11 - 7).implode('', $items);
    }

    private static function string(string $value): string
    {
        return self::control(2, strlen($value)).$value;
    }

    private static function uint(int $type, int $value): string
    {
        $bytes = self::uintBytes($value);

        return self::control($type, strlen($bytes)).$bytes;
    }

    private static function extendedUint(int $type, int $value): string
    {
        $bytes = self::uintBytes($value);

        return self::control(0, strlen($bytes)).chr($type - 7).$bytes;
    }

    private static function uintBytes(int $value): string
    {
        $bytes = '';

        while ($value > 0) {
            $bytes = chr($value & 0xFF).$bytes;
            $value >>= 8;
        }

        return $bytes;
    }

    private static function control(int $type, int $size): string
    {
        if ($size < 29) {
            return chr(($type << 5) | $size);
        }

        return chr(($type << 5) | 29).chr($size - 29);
    }
}
