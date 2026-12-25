<?php

namespace App\Support;

use App\Models\MediaAsset;
use Illuminate\Support\Facades\DB;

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
     * Writes an answer onto the row as it is now. A block stored after `$asset` was read is newer
     * than the answer and stays; `$mayLiftBlock` is false for a push, whose age is unknown.
     *
     * @param  array<string, mixed>  $data  a CDN media object
     */
    public static function store(MediaAsset $asset, array $data, bool $mayLiftBlock = true): MediaAsset
    {
        $mayLiftBlock = $mayLiftBlock && self::isBlocked((array) data_get($asset->metadata, 'cdn'));

        return DB::transaction(function () use ($asset, $data, $mayLiftBlock): MediaAsset {
            $row = MediaAsset::withTrashed()->lockForUpdate()->find($asset->getKey());

            if (! $row instanceof MediaAsset) {
                return $asset;
            }

            $metadata = (array) ($row->metadata ?? []);
            $existing = (array) ($metadata['cdn'] ?? []);
            $projected = array_merge($existing, self::project($data, $existing));

            if ($mayLiftBlock || ! self::isBlocked($existing) || self::isBlocked($projected)) {
                $metadata['cdn'] = $projected;

                if (self::isBlocked($existing) && MediaAssetUrl::cdnStateIsServable($projected['status'], $projected['scan_status'])) {
                    unset($metadata['refused']);
                }

                $row->forceFill(['metadata' => $metadata])->save();
            }

            return $asset->setRawAttributes($row->getAttributes(), true);
        });
    }

    /**
     * @param  array<string, mixed>  $cdn
     */
    private static function isBlocked(array $cdn): bool
    {
        return MediaAssetUrl::cdnTerminalUnusable($cdn) === 'blocked';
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
