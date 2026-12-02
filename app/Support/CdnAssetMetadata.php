<?php

namespace App\Support;

class CdnAssetMetadata
{
    /**
     * The projection of a CDN media object this application stores under `metadata.cdn`.
     *
     * Every writer shares it — the upload, the self-healing render, the state-change
     * webhook and the scheduled reconciler — because a field persisted by one and dropped
     * by another is invisible until something reads it. That already happened: `pages` was
     * read by the library to decide a book may be published and written by neither writer,
     * so every upload produced a book that could never be published.
     *
     * @param  array<string, mixed>  $data  a CDN media object
     * @param  array<string, mixed>  $existing  the `cdn` block already stored, if any
     * @return array<string, mixed>
     */
    public static function project(array $data, array $existing = []): array
    {
        $projected = [];

        // Fresh data that carries a status is a full answer, so a reason it omits is a reason the
        // CDN no longer has: keeping the old one would make a lifted block permanent here
        $authoritative = array_key_exists('status', $data);

        foreach (self::KEYS as $key) {
            $projected[$key] = $authoritative && $key === 'unavailable_reason'
                ? ($data[$key] ?? null)
                : ($data[$key] ?? ($existing[$key] ?? null));
        }

        return $projected;
    }

    /**
     * @var array<int, string>
     */
    private const KEYS = [
        'uuid',
        'type',
        'status',
        'visibility',
        'scan_status',
        'detected_mime_type',
        'preview_url',
        'variants',
        'width',
        'height',
        'duration',
        'created_at',
        'pages',
        'unavailable_reason',
    ];
}
