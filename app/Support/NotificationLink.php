<?php

namespace App\Support;

class NotificationLink
{
    public static function normalize(mixed $value): ?string
    {
        $link = trim((string) $value);

        return $link !== '' ? $link : null;
    }

    public static function isValid(mixed $value): bool
    {
        return self::normalize($value) === null || self::toSafeHref($value) !== null;
    }

    /**
     * The URL parser removes tab, LF and CR before it parses, so every href allow-check in this
     * product normalizes its candidate here and checks the form the browser will actually resolve.
     */
    public static function normalizeForParse(string $value): string
    {
        return trim(str_replace(["\t", "\n", "\r"], '', $value));
    }

    /**
     * A leading "//" or "/\" is protocol-relative: the browser resolves it against the page scheme
     * and leaves the origin the leading slash promises.
     */
    public static function isSameOriginPath(string $candidate): bool
    {
        return preg_match('#^/(?![/\\\\])#', $candidate) === 1;
    }

    public static function toSafeHref(mixed $value): ?string
    {
        $link = self::normalize($value);

        if ($link === null) {
            return null;
        }

        $link = self::normalizeForParse($link);

        if ($link === '') {
            return null;
        }

        if (preg_match('/^(javascript|data|vbscript):/i', $link) === 1) {
            return null;
        }

        if (str_starts_with($link, '/')) {
            return self::isSameOriginPath($link) ? $link : null;
        }

        if (filter_var($link, FILTER_VALIDATE_URL) === false) {
            return null;
        }

        $scheme = strtolower((string) parse_url($link, PHP_URL_SCHEME));

        if (! in_array($scheme, ['http', 'https'], true)) {
            return null;
        }

        $allowedDomains = array_filter(array_unique(array_map(
            static fn (mixed $domain): string => strtolower(trim((string) $domain)),
            (array) config('edugames.notification_link.allowed_domains', []),
        )));

        if (! empty($allowedDomains)) {
            $host = strtolower((string) parse_url($link, PHP_URL_HOST));
            $appHost = strtolower((string) parse_url((string) config('app.url', ''), PHP_URL_HOST));
            $allowedHosts = array_filter(array_unique(array_merge(
                $appHost !== '' ? [$appHost] : [],
                $allowedDomains,
            )));

            if (! in_array($host, $allowedHosts, true)) {
                return null;
            }
        }

        return $link;
    }

    public static function opensInNewTab(mixed $value): bool
    {
        $href = self::toSafeHref($value);

        return $href !== null && self::isExternal($href);
    }

    public static function toFrontendUrl(mixed $value): ?string
    {
        $href = self::toSafeHref($value);

        if ($href === null) {
            return null;
        }

        return self::isExternal($href)
            ? $href
            : Localization::appAbsoluteUrl($href);
    }

    private static function isExternal(string $href): bool
    {
        return preg_match('/^https?:\/\//i', $href) === 1;
    }
}
