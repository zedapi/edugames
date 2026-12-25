<?php

namespace App\Console\Commands;

use App\Models\MediaAsset;
use App\Services\Media\MediaUploadService;
use App\Support\MediaAssetReferences;
use Carbon\CarbonInterface;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Throwable;

/**
 * Storage hygiene sweep for media that nothing references any more:
 *
 *  a) files on the media disk with no media_assets row — typically written
 *     inside a DB transaction that later rolled back;
 *  b) media of content sets and covers of reading passages soft-deleted longer
 *     than the retention window.
 *
 * The `cdn` disk has no file listing, so a run for it covers (b) alone.
 *
 * Deletion only ever happens with --apply, only inside the media directories
 * below, and never when a database lookup fails (a partial read would make
 * every live file look orphaned).
 */
class PruneOrphanMediaCommand extends Command
{
    protected $signature = 'media:prune-orphans
        {--disk=local : Media disk to sweep}
        {--days=30 : Purge media of content sets and reading passages soft-deleted more than this many days ago}
        {--min-age-hours=24 : Ignore files younger than this, an upload may still be in flight}
        {--apply : Persist the deletions; without it the command only reports}
        {--dry-run : Force a report-only run even when --apply is passed}';

    protected $description = 'Report (or purge with --apply) orphaned media files and media of long soft-deleted content sets and reading passages.';

    /**
     * Every directory the app writes media_assets files into. Nothing outside
     * this list is ever touched.
     */
    private const MEDIA_DIRECTORIES = [
        'avatars',
        'blog',
        'content/covers',
        'content/questions',
        'games/online-quiz',
        'reading/covers',
        'support',
    ];

    /**
     * @var list<int>
     */
    private array $trashedSetIds = [];

    /**
     * @var list<int>
     */
    private array $trashedPassageIds = [];

    public function handle(MediaUploadService $mediaUploads): int
    {
        $disk = (string) $this->option('disk');
        $days = max(1, (int) $this->option('days'));
        $minAgeHours = max(1, (int) $this->option('min-age-hours'));
        $apply = (bool) $this->option('apply') && ! (bool) $this->option('dry-run');

        if ($apply && $disk === 'cdn' && ! $mediaUploads->usesCdn()) {
            $this->components->error('The CDN is not configured, nothing was deleted.');

            return self::FAILURE;
        }

        try {
            $trashedMedia = $this->trashedContentMedia($disk, $days);
            $orphanFiles = $disk === 'cdn' ? [] : $this->orphanFiles($disk, $minAgeHours);
        } catch (Throwable $exception) {
            report($exception);
            $this->components->error('Lookup failed, nothing was deleted: '.$exception->getMessage());

            return self::FAILURE;
        }

        $deletedAssets = 0;
        $deletedFiles = 0;

        if ($apply) {
            $deletedAssets = $this->purgeAssets($mediaUploads, $trashedMedia);
            $deletedFiles = $this->purgeFiles($disk, $orphanFiles);
        }

        $summary = [
            'disk' => $disk,
            'dry_run' => ! $apply,
            'retention_days' => $days,
            'min_age_hours' => $minAgeHours,
            'orphan_files' => count($orphanFiles),
            'trashed_content_assets' => count($trashedMedia),
            'deleted_files' => $deletedFiles,
            'deleted_assets' => $deletedAssets,
        ];

        if ($summary['orphan_files'] + $summary['trashed_content_assets'] > 0) {
            Log::warning('media.prune-orphans', $summary);
        } else {
            Log::info('media.prune-orphans', $summary);
        }

        $this->components->info($apply ? 'APPLIED' : 'DRY RUN (pass --apply to delete)');
        $this->table(['Metric', 'Count'], [
            ['Orphan files (no media_assets row)', $summary['orphan_files']],
            ["Assets of sets and passages trashed > {$days}d", $summary['trashed_content_assets']],
            ['Files deleted', $deletedFiles],
            ['Asset rows deleted', $deletedAssets],
        ]);

        if ($disk === 'cdn' && $trashedMedia !== []) {
            $this->table(['Media id'], array_map(static fn (int $id): array => [$id], $trashedMedia));
        }

        return self::SUCCESS;
    }

    /**
     * Media asset ids referenced only by content sets and reading passages soft-deleted before the cutoff.
     *
     * @return list<int>
     */
    private function trashedContentMedia(string $disk, int $days): array
    {
        $cutoff = now()->subDays($days);

        $this->trashedSetIds = $this->trashedIds('content_sets', $cutoff);
        $this->trashedPassageIds = $this->trashedIds('reading_passages', $cutoff);

        $mediaIds = [];

        foreach (array_chunk($this->trashedSetIds, 500) as $chunk) {
            $mediaIds = array_merge(
                $mediaIds,
                DB::table('content_sets')->whereIn('id', $chunk)->whereNotNull('cover_media_id')->pluck('cover_media_id')->all(),
                DB::table('content_items')->whereIn('set_id', $chunk)->whereNotNull('media_id')->pluck('media_id')->all(),
                DB::table('content_item_options')
                    ->join('content_items', 'content_items.id', '=', 'content_item_options.item_id')
                    ->whereIn('content_items.set_id', $chunk)
                    ->whereNotNull('content_item_options.media_id')
                    ->pluck('content_item_options.media_id')
                    ->all(),
            );
        }

        foreach (array_chunk($this->trashedPassageIds, 500) as $chunk) {
            $mediaIds = array_merge(
                $mediaIds,
                DB::table('reading_passages')->whereIn('id', $chunk)->whereNotNull('cover_media_id')->pluck('cover_media_id')->all(),
            );
        }

        $mediaIds = array_values(array_unique(array_map(static fn ($id): int => (int) $id, $mediaIds)));

        if ($mediaIds === []) {
            return [];
        }

        // A media asset can be shared: the same row may back both a long-trashed
        // set and a live (or recently-trashed) one. Never purge an asset that any
        // content outside the purge scope still references, or --apply would delete
        // a file that active content is still serving.
        $mediaIds = $this->withoutMediaReferencedOutside($mediaIds);

        if ($mediaIds === []) {
            return [];
        }

        // Keep the sweep to the requested disk so a CDN-backed row is not deleted
        // by a local-disk run (and vice versa).
        return MediaAsset::withTrashed()
            ->whereIn('id', $mediaIds)
            ->where('disk', $disk)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->all();
    }

    /**
     * @return list<int>
     */
    private function trashedIds(string $table, CarbonInterface $cutoff): array
    {
        return DB::table($table)
            ->whereNotNull('deleted_at')
            ->where('deleted_at', '<', $cutoff)
            ->pluck('id')
            ->map(static fn ($id): int => (int) $id)
            ->values()
            ->all();
    }

    /**
     * Drop media ids that any row outside the long-trashed sets and passages still references,
     * across every column MediaAssetReferences guards.
     *
     * @param  list<int>  $mediaIds
     * @return list<int>
     */
    private function withoutMediaReferencedOutside(array $mediaIds): array
    {
        $referenced = array_merge(
            MediaAssetReferences::referencedIds($mediaIds, $this->trashedSetIds, $this->trashedPassageIds),
            MediaAssetReferences::otherReferencedIds($mediaIds),
        );

        return array_values(array_diff($mediaIds, $referenced));
    }

    /**
     * Files under the media directories that no media_assets row points at.
     * Rows soft-deleted in media_assets still count as known: their file is kept
     * so the row can be restored. Files of long-trashed sets are handled by
     * purgeAssets(), which deletes the row and its file together.
     *
     * @return list<string>
     */
    private function orphanFiles(string $disk, int $minAgeHours): array
    {
        $known = [];

        MediaAsset::withTrashed()
            ->where('disk', $disk)
            ->select(['id', 'path'])
            ->chunkById(2000, function ($assets) use (&$known): void {
                foreach ($assets as $asset) {
                    $known[$this->normalize((string) $asset->path)] = true;
                }
            });

        $filesystem = Storage::disk($disk);
        $cutoff = now()->subHours($minAgeHours)->getTimestamp();
        $orphans = [];

        foreach (self::MEDIA_DIRECTORIES as $directory) {
            foreach ($filesystem->allFiles($directory) as $path) {
                $normalized = $this->normalize((string) $path);

                if (isset($known[$normalized]) || ! $this->isManagedPath($normalized)) {
                    continue;
                }

                // A file written moments ago may belong to a row that is not
                // committed yet; only sweep what has been settled for a while.
                if ($filesystem->lastModified($path) >= $cutoff) {
                    continue;
                }

                $orphans[] = $normalized;
            }
        }

        return $orphans;
    }

    /**
     * @param  list<int>  $assetIds
     */
    private function purgeAssets(MediaUploadService $mediaUploads, array $assetIds): int
    {
        $purged = 0;

        foreach (array_chunk($assetIds, 200) as $chunk) {
            foreach (MediaAsset::withTrashed()->whereIn('id', $chunk)->get() as $asset) {
                $deleted = MediaAssetReferences::purge(
                    $asset,
                    fn (MediaAsset $row) => $mediaUploads->deleteAssetFile($row),
                    $this->trashedSetIds,
                    withOtherColumns: true,
                    exceptPassageIds: $this->trashedPassageIds,
                );

                if ($deleted) {
                    $purged++;
                }
            }
        }

        return $purged;
    }

    /**
     * @param  list<string>  $paths
     */
    private function purgeFiles(string $disk, array $paths): int
    {
        if ($paths === []) {
            return 0;
        }

        $filesystem = Storage::disk($disk);
        $deleted = 0;

        foreach ($paths as $path) {
            if (! $this->isManagedPath($path)) {
                continue;
            }

            if ($filesystem->delete($path)) {
                $deleted++;
            }
        }

        return $deleted;
    }

    private function isManagedPath(string $path): bool
    {
        if ($path === '' || str_contains($path, '..')) {
            return false;
        }

        foreach (self::MEDIA_DIRECTORIES as $directory) {
            if (str_starts_with($path, $directory.'/')) {
                return true;
            }
        }

        return false;
    }

    private function normalize(string $path): string
    {
        return ltrim(str_replace('\\', '/', $path), '/');
    }
}
