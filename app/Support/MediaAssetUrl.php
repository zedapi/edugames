<?php

namespace App\Support;

use App\Models\MediaAsset;

class MediaAssetUrl
{
    /**
     * The only two delivery path shapes the CDN contract defines: /f/ for public
     * assets and /s/ for signed, expiring ones.
     */
    private const DELIVERY_PATH_PREFIXES = ['/f/', '/s/'];

    /**
     * CDN scan outcomes that mean the bytes must not be used, wherever they are read.
     * `error` is here because a scan that errored is not a scan that passed.
     */
    public const BLOCKED_SCAN_STATUSES = ['infected', 'malicious', 'quarantined', 'failed', 'error'];

    /**
     * CDN scan outcomes that mean the bytes were scanned and passed. `skipped` is absent
     * on purpose: the CDN emits it only from its null scanner, so on a live asset it is
     * evidence that nothing was scanned rather than a pass. `pending` is absent for the
     * same reason — a scan that has not finished is not a scan that passed.
     */
    public const CLEAN_SCAN_STATUSES = ['clean', 'passed', 'ready', 'completed'];

    /**
     * The terminal statuses a CDN row can carry with no reason of its own, each mapped to the
     * reason the uploader is shown. The quiz relay mirrors this list
     * (`realtime/lib/media-unusable.cjs`), and its own test compares the two.
     */
    public const UNUSABLE_STATUSES = ['quarantined' => 'infected', 'failed' => 'encode_failed'];

    /**
     * The CDN's own client-facing reasons an asset cannot be used, none of which a later poll
     * can clear (`cdn.edugames.uz/app/schemas.py` → `unavailable_reason`).
     */
    public const UNUSABLE_REASONS = ['blocked', 'infected', 'encode_failed', 'deleted'];

    /**
     * Long-edge caps of the CDN size variants, smallest first.
     */
    private const VARIANT_EDGES = ['thumb' => 256, 'small' => 640, 'medium' => 1280];

    public static function image(?MediaAsset $asset, ?string $locale = null): ?string
    {
        if (! $asset || ! $asset->exists || ! $asset->uuid) {
            return null;
        }

        $cdnPreviewUrl = self::cdnPreviewUrl($asset);
        if ($cdnPreviewUrl !== null) {
            return $cdnPreviewUrl;
        }

        // A CDN state no waiting can improve has no picture to link: the origin route would
        // answer 404 to everybody, its owner included, so no reader is handed a dead URL
        // (`reports/media-blocked-feedback-20261020/`). A state still processing keeps the
        // route, which is also the path that heals a stale projection.
        if (self::isCdnBacked($asset) && self::cdnTerminalUnusable((array) data_get($asset->metadata, 'cdn')) !== null) {
            return null;
        }

        try {
            return route('media.images.show', [
                'locale' => Localization::normalize($locale) ?? app()->getLocale() ?? Localization::defaultLocale(),
                'mediaAsset' => $asset,
            ], false);
        } catch (\Throwable) {
            return null;
        }
    }

    public static function imageVariant(?MediaAsset $asset, string $variant, ?string $locale = null): ?string
    {
        return self::cdnVariantUrl($asset, $variant) ?? self::image($asset, $locale);
    }

    /**
     * @return array{int, int}|null
     */
    public static function dimensions(?MediaAsset $asset): ?array
    {
        $width = (int) (data_get($asset?->metadata, 'cdn.width') ?: data_get($asset?->metadata, 'width'));
        $height = (int) (data_get($asset?->metadata, 'cdn.height') ?: data_get($asset?->metadata, 'height'));

        return $width > 0 && $height > 0 ? [$width, $height] : null;
    }

    public static function srcset(?MediaAsset $asset): ?string
    {
        $full = self::cdnPreviewUrl($asset);
        $dimensions = self::dimensions($asset);

        if ($full === null || $dimensions === null || self::isAnimated($asset, $full) || ! self::isSrcsetSafe($full)) {
            return null;
        }

        [$width, $height] = $dimensions;

        $longEdge = max($width, $height);
        $candidates = [];

        foreach (self::VARIANT_EDGES as $variant => $edge) {
            $url = self::cdnVariantUrl($asset, $variant);

            if ($url === null || $edge >= $longEdge || ! self::isSrcsetSafe($url)) {
                continue;
            }

            $candidates[] = $url.' '.max(1, (int) round($width * $edge / $longEdge)).'w';
        }

        if ($candidates === []) {
            return null;
        }

        $candidates[] = $full.' '.$width.'w';

        return implode(', ', $candidates);
    }

    private static function isAnimated(?MediaAsset $asset, string $full): bool
    {
        return strtolower((string) $asset?->mime_type) === 'image/gif'
            || str_ends_with(strtolower((string) parse_url($full, PHP_URL_PATH)), '.gif');
    }

    public static function isSrcsetSafe(string $url): bool
    {
        return ! preg_match('/[\s,]/', $url);
    }

    public static function isCdnBacked(?MediaAsset $asset): bool
    {
        return $asset instanceof MediaAsset
            && (string) $asset->disk === 'cdn'
            && is_string(data_get($asset->metadata, 'cdn.uuid'));
    }

    public static function cdnPreviewUrl(?MediaAsset $asset): ?string
    {
        if (! self::cdnAssetIsServable($asset)) {
            return null;
        }

        return self::sanitizeCdnUrl(data_get($asset?->metadata, 'cdn.preview_url'));
    }

    public static function cdnVariantUrl(?MediaAsset $asset, string $variant): ?string
    {
        if (! self::cdnAssetIsServable($asset)) {
            return null;
        }

        return self::sanitizeCdnUrl(data_get($asset?->metadata, 'cdn.variants.'.$variant));
    }

    public static function cdnAssetIsServable(?MediaAsset $asset): bool
    {
        return self::cdnStateIsServable(
            data_get($asset?->metadata, 'cdn.status'),
            data_get($asset?->metadata, 'cdn.scan_status'),
        );
    }

    /**
     * The client-facing reason a CDN state will never become servable by waiting, or `null` when
     * waiting may still help. A `ready` asset is never terminal here: a stored
     * `unavailable_reason` outlives the block it described, because the CDN sends no event when an
     * operator lifts one (`reports/media-blocked-feedback-20261020/` and the CDN's own
     * `docs/API-CHANGELOG.md`).
     *
     * @param  array<string, mixed>|null  $cdn
     */
    public static function cdnTerminalUnusable(?array $cdn): ?string
    {
        $status = strtolower(trim((string) ($cdn['status'] ?? '')));
        $scan = strtolower(trim((string) ($cdn['scan_status'] ?? '')));
        $reason = strtolower(trim((string) ($cdn['unavailable_reason'] ?? '')));

        if ($status === 'ready' && in_array($scan, self::CLEAN_SCAN_STATUSES, true)) {
            return null;
        }

        if (in_array($reason, self::UNUSABLE_REASONS, true)) {
            return $reason;
        }

        if (in_array($scan, self::BLOCKED_SCAN_STATUSES, true)) {
            return $scan === 'infected' || $scan === 'malicious' || $scan === 'quarantined'
                ? 'infected'
                : 'encode_failed';
        }

        return self::UNUSABLE_STATUSES[$status] ?? null;
    }

    /**
     * The client-visible CDN status vocabulary is frozen at processing|ready|failed, and a
     * blocked or deleted asset reads back as failed. Only a positive "ready" may produce a
     * URL: an absent, stale or unrecognised state must fail closed rather than be trusted.
     *
     * The scan is read the same way. Refusing a blocklist would let `skipped`, `pending`
     * and every future value through, and this is the gate that decides whether a signed
     * credential is minted for a library PDF.
     */
    public static function cdnStateIsServable(mixed $status, mixed $scanStatus): bool
    {
        if (! is_scalar($status) || strtolower(trim((string) $status)) !== 'ready') {
            return false;
        }

        $scan = is_scalar($scanStatus) ? strtolower(trim((string) $scanStatus)) : '';

        return in_array($scan, self::CLEAN_SCAN_STATUSES, true);
    }

    /**
     * These URLs end up in redirect()->away(); pinning them to the configured
     * CDN host keeps a poisoned metadata row or CDN response from becoming an
     * open redirect on our origin.
     */
    public static function sanitizeCdnUrl(mixed $url): ?string
    {
        if (! is_string($url) || ! str_starts_with($url, 'https://')) {
            return null;
        }

        $host = strtolower((string) parse_url($url, PHP_URL_HOST));
        $allowed = strtolower((string) parse_url((string) config('edugames.media.cdn.base_url'), PHP_URL_HOST));

        if ($host === '' || $host !== $allowed) {
            return null;
        }

        // The host pin alone still accepts a hand-built path, which would bypass HMAC
        // upload, magic-byte checks, scanning and expiry. The contract defines exactly
        // two delivery shapes; anything else is not a media URL.
        $path = (string) parse_url($url, PHP_URL_PATH);

        foreach (self::DELIVERY_PATH_PREFIXES as $prefix) {
            if (str_starts_with($path, $prefix)) {
                return $url;
            }
        }

        return null;
    }

    public static function cdnUuid(?MediaAsset $asset): ?string
    {
        $uuid = data_get($asset?->metadata, 'cdn.uuid');

        return is_string($uuid) ? $uuid : null;
    }
}
