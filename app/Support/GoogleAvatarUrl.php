<?php

namespace App\Support;

class GoogleAvatarUrl
{
    public const FETCH_SIZE = 512;

    private const HOST_PATTERN = '/^lh\d+\.googleusercontent\.com$/';

    public static function isGoogleHosted(string $url): bool
    {
        if (! str_starts_with($url, 'https://')) {
            return false;
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        return $host !== '' && preg_match(self::HOST_PATTERN, $host) === 1;
    }

    public static function requestsFetchSize(string $url): bool
    {
        $path = (string) parse_url($url, PHP_URL_PATH);
        $sizeOption = 's'.self::FETCH_SIZE.'-c';

        return str_ends_with($path, '='.$sizeOption) || preg_match('#/'.$sizeOption.'/[^/]+$#', $path) === 1;
    }

    public static function sized(string $url, int $size = self::FETCH_SIZE): string
    {
        $parts = parse_url($url);
        $path = (string) ($parts['path'] ?? '');

        if (! self::isGoogleHosted($url) || $path === '') {
            return $url;
        }

        $sizeOption = 's'.$size.'-c';

        if (preg_match('#^/a-?/#', $path) === 1) {
            $equals = strrpos($path, '=');
            $path = ($equals === false ? $path : substr($path, 0, $equals)).'='.$sizeOption;
        } else {
            $path = (string) preg_replace('#/s\d+(-c)?/([^/]+)$#', '/'.$sizeOption.'/$2', $path);
        }

        $query = [];
        parse_str((string) ($parts['query'] ?? ''), $query);
        unset($query['sz']);

        return 'https://'.$parts['host'].$path.($query === [] ? '' : '?'.http_build_query($query));
    }
}
