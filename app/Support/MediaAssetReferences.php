<?php

namespace App\Support;

use App\Exceptions\PurgedMediaException;
use App\Models\MediaAsset;
use App\Services\Media\CdnMediaRefused;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

final class MediaAssetReferences
{
    /**
     * Rows of soft-deleted content sets and passages still count; the online-quiz columns have no
     * foreign key.
     *
     * @var array<string, string>
     */
    public const COLUMNS = [
        'content_items' => 'media_id',
        'content_item_options' => 'media_id',
        'content_sets' => 'cover_media_id',
        'online_quiz_questions' => 'image_media_id',
        'online_quiz_subjects' => 'cover_media_id',
        'reading_passages' => 'cover_media_id',
    ];

    /**
     * The platform's own publications. Trashed rows count, and account erasure keeps these uploads.
     *
     * @var list<array{string, string}>
     */
    public const EDITORIAL_COLUMNS = [
        ['library_books', 'pdf_media_id'],
        ['library_books', 'cover_media_id'],
        ['blog_categories', 'image_media_id'],
        ['blog_posts', 'cover_image_media_id'],
    ];

    /**
     * Holders outside COLUMNS. Account erasure removes the avatar and the support files.
     *
     * @var list<array{string, string}>
     */
    public const OTHER_COLUMNS = [
        ...self::EDITORIAL_COLUMNS,
        ['profiles', 'avatar_media_id'],
        ['support_attachments', 'media_id'],
    ];

    /**
     * @param  list<int>  $assetIds
     * @return list<int>
     */
    public static function otherReferencedIds(array $assetIds): array
    {
        return self::idsHeldBy(self::OTHER_COLUMNS, $assetIds);
    }

    /**
     * @param  list<int>  $assetIds
     * @return list<int>
     */
    public static function editorialReferencedIds(array $assetIds): array
    {
        return self::idsHeldBy(self::EDITORIAL_COLUMNS, $assetIds);
    }

    /**
     * @param  list<array{string, string}>  $holders
     * @param  list<int>  $assetIds
     * @return list<int>
     */
    private static function idsHeldBy(array $holders, array $assetIds): array
    {
        $referenced = [];

        foreach (array_chunk(array_values(array_unique($assetIds)), 500) as $chunk) {
            foreach ($holders as [$table, $column]) {
                foreach (DB::table($table)->whereIn($column, $chunk)->distinct()->pluck($column) as $id) {
                    $referenced[(int) $id] = true;
                }
            }
        }

        return array_keys($referenced);
    }

    public static function ensureNotPurged(int|string $identifier): void
    {
        // A plain read sees the save's older snapshot, which can still hold a purged row.
        if (MediaIdentifier::scope(MediaAsset::query(), $identifier)->sharedLock()->first(['id']) !== null) {
            return;
        }

        throw new PurgedMediaException;
    }

    public static function gone(string $errorKey, ?string $item = null): ValidationException
    {
        return ValidationException::withMessages([
            $errorKey => $item === null
                ? __('games.errors.media_gone_cover')
                : __('games.errors.media_gone', ['item' => $item]),
        ]);
    }

    /**
     * The upload is stored but unusable — blocked by moderation, infected or undecodable — so the
     * save refuses the slot that names it rather than persisting a question with a dead picture
     * (`reports/media-blocked-feedback-20261020/`).
     */
    public static function unusable(string $errorKey, ?string $item, string $reason, ?string $reference): ValidationException
    {
        $message = CdnMediaRefused::messageFor($reason, $reference);

        return ValidationException::withMessages([
            $errorKey => $item === null ? $message : __('games.errors.media_unusable', ['item' => $item, 'message' => $message]),
        ]);
    }

    public static function isReferenced(int $assetId): bool
    {
        foreach (self::COLUMNS as $table => $column) {
            if (DB::table($table)->where($column, $assetId)->exists()) {
                return true;
            }
        }

        return false;
    }

    /**
     * Inside an open transaction the purge waits for its commit: an earlier read there would pin an older
     * snapshot for the re-check. Returns false while deferred.
     *
     * @param  callable(MediaAsset): void  $deleteFile
     * @param  list<int>  $exceptSetIds
     * @param  list<int>  $exceptPassageIds
     */
    public static function purge(
        MediaAsset $asset,
        callable $deleteFile,
        array $exceptSetIds = [],
        bool $withOtherColumns = false,
        array $exceptPassageIds = [],
    ): bool {
        $purged = false;

        DB::afterCommit(function () use ($asset, $deleteFile, $exceptSetIds, $withOtherColumns, $exceptPassageIds, &$purged): void {
            $purged = self::purgeNow($asset, $deleteFile, $exceptSetIds, $withOtherColumns, $exceptPassageIds);
        });

        return $purged;
    }

    /**
     * The row lock is the transaction's first read, so the reference check after its wait sees every
     * holder that committed meanwhile; every claim locks the same row. The file goes only
     * after the row delete commits.
     *
     * @param  callable(MediaAsset): void  $deleteFile
     * @param  list<int>  $exceptSetIds
     * @param  list<int>  $exceptPassageIds
     */
    private static function purgeNow(
        MediaAsset $asset,
        callable $deleteFile,
        array $exceptSetIds,
        bool $withOtherColumns,
        array $exceptPassageIds,
    ): bool {
        $assetId = (int) $asset->getKey();

        $purged = DB::transaction(function () use ($assetId, $exceptSetIds, $withOtherColumns, $exceptPassageIds): ?MediaAsset {
            $row = MediaAsset::withTrashed()->whereKey($assetId)->lockForUpdate()->first();

            if (! $row instanceof MediaAsset) {
                return null;
            }

            $referenced = $exceptSetIds === [] && $exceptPassageIds === []
                ? self::isReferenced($assetId)
                : self::referencedIds([$assetId], $exceptSetIds, $exceptPassageIds) !== [];

            if ($referenced || ($withOtherColumns && self::otherReferencedIds([$assetId]) !== [])) {
                Log::info('media.purge.skipped_referenced', ['media_asset_id' => $assetId]);

                return null;
            }

            // A moderation block is kept whole — row and CDN object — so an operator can lift it
            // and the upload comes back. Purging the row here would leave the object behind with
            // nothing pointing at it, which is the opposite of what O-265 asks
            if (MediaAssetUrl::cdnTerminalUnusable((array) data_get($row->metadata, 'cdn')) === 'blocked') {
                Log::info('media.purge.skipped_blocked', ['media_asset_id' => $assetId]);

                return null;
            }

            $row->forceDelete();

            return $row;
        }, 3);

        if (! $purged instanceof MediaAsset) {
            return false;
        }

        $deleteFile($purged);

        return true;
    }

    /**
     * @param  list<int>  $assetIds
     * @param  list<int>  $exceptSetIds
     * @param  list<int>  $exceptPassageIds
     * @return list<int>
     */
    public static function referencedIds(array $assetIds, array $exceptSetIds = [], array $exceptPassageIds = []): array
    {
        $referenced = [];

        foreach (array_chunk(array_values(array_unique($assetIds)), 500) as $chunk) {
            foreach (self::COLUMNS as $table => $column) {
                $query = DB::table($table)->whereIn($table.'.'.$column, $chunk);
                self::excludeSets($query, $table, $exceptSetIds);

                if ($table === 'reading_passages' && $exceptPassageIds !== []) {
                    $query->whereNotIn('reading_passages.id', $exceptPassageIds);
                }

                foreach ($query->distinct()->pluck($table.'.'.$column) as $id) {
                    $referenced[(int) $id] = true;
                }
            }
        }

        return array_keys($referenced);
    }

    /**
     * @param  list<int>  $setIds
     */
    private static function excludeSets(Builder $query, string $table, array $setIds): void
    {
        if ($setIds === []) {
            return;
        }

        if ($table === 'content_sets') {
            $query->whereNotIn('content_sets.id', $setIds);
        } elseif ($table === 'content_items') {
            $query->whereNotIn('content_items.set_id', $setIds);
        } elseif ($table === 'content_item_options') {
            $query->join('content_items', 'content_items.id', '=', 'content_item_options.item_id')
                ->whereNotIn('content_items.set_id', $setIds);
        }
    }
}
