<?php

namespace App\Support;

use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Media\CdnMediaClient;
use App\Services\Media\CdnMediaRefused;
use App\Services\Media\MediaUploadService;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

/**
 * Moves imported game images (find-pair / quiz / true-false / grouping) that the SQL
 * importers preserved as answer-payload path markers into the app's standard
 * media pipeline: a media_assets row attached via content_items.media_id /
 * content_item_options.media_id, stored through the configured media backend
 * (CDN when enabled, local disk otherwise). Idempotent: rows already carrying
 * a media_id are left untouched (only their stale path marker is
 * cleared).
 */
final class LegacyGameMediaImporter
{
    private const DISK = 'local';

    private const TARGET_DIR = 'content/questions';

    /**
     * Raster formats only. SVG is deliberately excluded: it can carry inline
     * scripts and the media controller serves assets from the app origin, so a
     * legacy SVG would be a stored-XSS vector. The regular upload path
     * (UploadPolicy/ImageUploadService) rejects it for the same reason.
     */
    private const EXTENSION_MIME = [
        'jpg' => 'image/jpeg',
        'jpeg' => 'image/jpeg',
        'jfif' => 'image/jpeg',
        'png' => 'image/png',
        'gif' => 'image/gif',
        'webp' => 'image/webp',
        'bmp' => 'image/bmp',
        'avif' => 'image/avif',
    ];

    /**
     * Sniffed content types accepted for the extensions above. Kept separate
     * because mime_content_type() reports BMP/JPEG under several aliases.
     */
    private const ALLOWED_MIME = [
        'image/jpeg',
        'image/pjpeg',
        'image/png',
        'image/gif',
        'image/webp',
        'image/bmp',
        'image/x-bmp',
        'image/x-ms-bmp',
        'image/avif',
        'image/avif-sequence',
    ];

    private string $sourceBase;

    /** @var array<int, bool> */
    private array $ownerExistsCache = [];

    /** @var array<string, MediaAsset|null> */
    private array $assetReuseCache = [];

    private ?CdnUploadPacer $pacer = null;

    public function __construct(
        ?string $sourceBase = null,
        private readonly ?MediaUploadService $mediaUploads = null,
    ) {
        $this->sourceBase = rtrim($sourceBase ?? base_path('tmp/users_for_migrate'), '/\\');
    }

    public static function make(?string $sourceBase = null): self
    {
        return new self($sourceBase);
    }

    /**
     * @return array<string, mixed>
     */
    public function preview(): array
    {
        return $this->run(false);
    }

    /**
     * @return array<string, mixed>
     */
    public function apply(): array
    {
        return $this->run(true);
    }

    /**
     * @return array<string, mixed>
     */
    private function run(bool $apply): array
    {
        $report = [
            'items' => ['scanned' => 0, 'updated' => 0],
            'images' => ['total' => 0, 'migrated' => 0, 'already_linked' => 0, 'missing_file' => 0, 'unsupported_type' => 0, 'missing_owner' => 0, 'refused' => 0],
            'by_game' => ['true_false' => 0, 'jeopardy' => 0, 'match_pair' => 0, 'grouping_group' => 0, 'grouping_element' => 0],
        ];

        ContentItem::query()
            ->whereIn('type', [
                GameContentService::ITEM_TRUE_FALSE,
                GameContentService::ITEM_JEOPARDY,
                GameContentService::ITEM_MATCH_PAIR,
                GameContentService::ITEM_GROUPING_GROUP,
                GameContentService::ITEM_GROUPING_ELEMENT,
            ])
            ->with(['set:id,owner_id', 'options' => fn ($q) => $q->orderBy('sort_order')])
            ->chunkById(200, function ($items) use ($apply, &$report): void {
                foreach ($items as $item) {
                    $report['items']['scanned']++;
                    if ($this->processItem($item, $apply, $report)) {
                        $report['items']['updated']++;
                    }
                }
            });

        return $report;
    }

    /**
     * @param  array<string, mixed>  $report
     */
    private function processItem(ContentItem $item, bool $apply, array &$report): bool
    {
        $payload = is_array($item->answer_payload) ? $item->answer_payload : [];
        $ownerId = (int) ($item->set->owner_id ?? 0) ?: null;
        $type = (string) $item->type;

        $jobs = $this->jobsFor($type, $payload, $item);

        if ($jobs === []) {
            return false;
        }

        $dirty = false;
        $optionDirty = null;

        foreach ($jobs as $job) {
            $report['images']['total']++;

            $target = $job['target'];
            $hasMedia = $target instanceof ContentItemOption
                ? $target->media_id !== null
                : $item->media_id !== null;

            // Already linked on a previous run — just drop the stale marker.
            if ($hasMedia) {
                $report['images']['already_linked']++;
                $payload = $this->forgetMany($payload, $job['keys']);
                $dirty = true;

                continue;
            }

            $absolute = $this->resolveFile($job['path']);

            if ($absolute === null) {
                $report['images']['missing_file']++;
                if ($apply) {
                    $payload = $this->forgetMany($payload, $job['keys']);
                    $dirty = true;
                }

                continue;
            }

            if (! $this->isSupportedImage($absolute)) {
                $report['images']['unsupported_type']++;
                if ($apply) {
                    $payload = $this->forgetMany($payload, $job['keys']);
                    $dirty = true;
                }

                Log::warning('imported media skipped unsupported file type', [
                    'path' => $job['path'],
                    'item_id' => $item->getKey(),
                ]);

                continue;
            }

            if (! $this->ownerExists($ownerId)) {
                $report['images']['missing_owner']++;
                if ($apply) {
                    $payload = $this->forgetMany($payload, $job['keys']);
                    $dirty = true;
                }

                Log::warning('imported media skipped item without a valid owner', [
                    'path' => $job['path'],
                    'item_id' => $item->getKey(),
                    'owner_id' => $ownerId,
                ]);

                continue;
            }

            if ($apply) {
                try {
                    $asset = $this->storeAsset($absolute, $ownerId);
                } catch (CdnMediaRefused $exception) {
                    // One refused picture must not abandon the rest of the run.
                    Log::warning('imported media skipped a refused upload', [
                        'path' => $job['path'],
                        'item_id' => $item->getKey(),
                        'reason' => $exception->safeReason(),
                    ]);
                    $report['images']['refused']++;

                    continue;
                }

                if ($target instanceof ContentItemOption) {
                    $target->media_id = $asset->getKey();
                    $optionDirty = $target;
                } else {
                    $item->media_id = $asset->getKey();
                }

                $payload = $this->forgetMany($payload, $job['keys']);
                $dirty = true;
            }

            $report['images']['migrated']++;
            $report['by_game'][$type] = ($report['by_game'][$type] ?? 0) + 1;
        }

        if ($apply && $dirty) {
            $item->answer_payload = $payload;
            $item->save();

            if ($optionDirty instanceof ContentItemOption) {
                $optionDirty->save();
            }

            return true;
        }

        return false;
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return list<array{path: string, keys: list<string>, target: ContentItem|ContentItemOption}>
     */
    private function jobsFor(string $type, array $payload, ContentItem $item): array
    {
        $jobs = [];

        if ($type === GameContentService::ITEM_MATCH_PAIR) {
            $left = $this->firstPath($payload, ['left.pending_media_path', 'left.legacy_media']);
            if ($left !== null) {
                $jobs[] = ['path' => $left['path'], 'keys' => $left['keys'], 'target' => $item];
            }

            $right = $this->firstPath($payload, ['right.pending_media_path', 'right.legacy_media']);
            $option = $item->options->sortBy('sort_order')->first();
            if ($right !== null && $option instanceof ContentItemOption) {
                $jobs[] = ['path' => $right['path'], 'keys' => $right['keys'], 'target' => $option];
            }

            return $jobs;
        }

        if ($type === GameContentService::ITEM_GROUPING_GROUP) {
            $path = $this->firstPath($payload, ['pending_background_path', 'legacy_background']);
            if ($path !== null) {
                $jobs[] = ['path' => $path['path'], 'keys' => $path['keys'], 'target' => $item];
            }

            return $jobs;
        }

        $path = $this->firstPath($payload, ['pending_media_path', 'legacy_media']);
        if ($path !== null) {
            $jobs[] = ['path' => $path['path'], 'keys' => $path['keys'], 'target' => $item];
        }

        return $jobs;
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    private function path(array $payload, string $key): ?string
    {
        $value = data_get($payload, $key);

        return is_string($value) && trim($value) !== '' ? trim($value) : null;
    }

    /**
     * @param  list<string>  $keys
     * @return array{path: string, keys: list<string>}|null
     */
    private function firstPath(array $payload, array $keys): ?array
    {
        foreach ($keys as $key) {
            $path = $this->path($payload, $key);

            if ($path !== null) {
                return ['path' => $path, 'keys' => $keys];
            }
        }

        return null;
    }

    private function resolveFile(string $legacyPath): ?string
    {
        $relative = trim(str_replace(['\\', '/'], DIRECTORY_SEPARATOR, $legacyPath), DIRECTORY_SEPARATOR);
        $absolute = $this->sourceBase.DIRECTORY_SEPARATOR.$relative;

        if ($resolved = $this->containedFile($absolute)) {
            return $resolved;
        }

        $fallback = $this->sourceBase
            .DIRECTORY_SEPARATOR.'uploads'
            .DIRECTORY_SEPARATOR.basename(dirname($relative))
            .DIRECTORY_SEPARATOR.basename($relative);

        return $this->containedFile($fallback);
    }

    private function containedFile(string $candidate): ?string
    {
        $base = realpath($this->sourceBase);
        $path = realpath($candidate);

        if ($base === false || $path === false || ! is_file($path)) {
            return null;
        }

        $normalizedBase = rtrim(str_replace('\\', '/', $base), '/').'/';
        $normalizedPath = str_replace('\\', '/', $path);

        return str_starts_with($normalizedPath, $normalizedBase) ? $path : null;
    }

    private function storeAsset(string $absolute, int $ownerId): MediaAsset
    {
        $binary = File::get($absolute);
        $sourceHash = sha1($binary);
        $extension = strtolower(pathinfo($absolute, PATHINFO_EXTENSION)) ?: 'jpg';
        $mimeType = $this->mimeFor($absolute, $extension);

        if (in_array($mimeType, ['image/avif', 'image/avif-sequence'], true)) {
            $extension = 'avif';
        }

        $dimensions = @getimagesizefromstring($binary);
        $metadata = ['source' => 'import'];
        $metadata['source_hash'] = $sourceHash;

        $sourcePath = $this->legacyPublicPath($absolute);
        if ($sourcePath !== null) {
            $metadata['origin_path'] = $sourcePath;
        }

        if (is_array($dimensions)) {
            $metadata['width'] = (int) ($dimensions[0] ?? 0);
            $metadata['height'] = (int) ($dimensions[1] ?? 0);
        }

        if ($existing = $this->reusableAsset($ownerId, $sourceHash, $sourcePath)) {
            return $existing;
        }

        $this->pace($ownerId);

        return $this->mediaUploads()->storeBinary(
            refuseUnusable: true,
            user: $this->actingUser($ownerId),
            contents: $binary,
            originalName: basename($absolute),
            mimeType: $mimeType,
            kind: GameContentService::QUESTION_IMAGE_KIND,
            visibility: 'public',
            localStore: function () use ($absolute, $binary, $extension, $ownerId, $metadata, $mimeType): MediaAsset {
                $path = self::TARGET_DIR.'/'.Str::uuid().'.'.$extension;

                Storage::disk(self::DISK)->put($path, $binary);

                return MediaAsset::query()->create([
                    'user_id' => $ownerId,
                    'disk' => self::DISK,
                    'path' => $path,
                    'original_name' => basename($absolute),
                    'mime_type' => $mimeType,
                    'size_bytes' => strlen($binary),
                    'kind' => GameContentService::QUESTION_IMAGE_KIND,
                    'metadata' => $metadata,
                ]);
            },
            metadata: $metadata,
        );
    }

    private function reusableAsset(int $ownerId, string $sourceHash, ?string $sourcePath): ?MediaAsset
    {
        $cacheKey = $ownerId.'|'.$sourceHash.'|'.($sourcePath ?? '');

        if (array_key_exists($cacheKey, $this->assetReuseCache)) {
            return $this->assetReuseCache[$cacheKey];
        }

        $query = MediaAsset::query()
            ->where('user_id', $ownerId)
            ->whereNull('deleted_at')
            ->where(function ($candidate) use ($sourceHash, $sourcePath): void {
                $candidate->where('metadata->source_hash', $sourceHash);

                if ($sourcePath !== null) {
                    $candidate->orWhere('metadata->origin_path', $sourcePath);
                }
            })
            ->orderBy('id');

        return $this->assetReuseCache[$cacheKey] = $query->first();
    }

    /**
     * A legacy file only enters the media pipeline when BOTH its extension and
     * its sniffed content type are known raster image types. This keeps SVG (and
     * anything else that can execute in the browser) out, even when it is
     * disguised behind an image extension.
     */
    private function isSupportedImage(string $absolute): bool
    {
        $extension = strtolower(pathinfo($absolute, PATHINFO_EXTENSION));

        if (! array_key_exists($extension, self::EXTENSION_MIME)) {
            return false;
        }

        $detected = $this->detectMime($absolute);

        // Fail closed: only import when the sniffed content type is positively a
        // known allowed raster image. A file we cannot sniff is rejected rather
        // than trusted on its extension alone (SVG/HTML disguised as an image).
        return $detected !== null && in_array($detected, self::ALLOWED_MIME, true);
    }

    private function mimeFor(string $absolute, string $extension): string
    {
        $detected = $this->detectMime($absolute);

        if ($detected !== null && in_array($detected, self::ALLOWED_MIME, true)) {
            return $detected;
        }

        return self::EXTENSION_MIME[$extension] ?? 'application/octet-stream';
    }

    private function detectMime(string $absolute): ?string
    {
        if (function_exists('mime_content_type')) {
            $mime = @mime_content_type($absolute);

            if (is_string($mime) && $mime !== '') {
                return strtolower($mime);
            }
        }

        // Fall back to a real image decode so a host without the fileinfo
        // extension does not fail every legacy image closed.
        $info = @getimagesize($absolute);

        return is_array($info) && ! empty($info['mime'])
            ? strtolower((string) $info['mime'])
            : null;
    }

    private function legacyPublicPath(string $absolute): ?string
    {
        $normalizedBase = str_replace('\\', '/', $this->sourceBase);
        $normalizedAbsolute = str_replace('\\', '/', $absolute);

        if (! str_starts_with($normalizedAbsolute, $normalizedBase.'/')) {
            return null;
        }

        return '/'.ltrim(substr($normalizedAbsolute, strlen($normalizedBase)), '/');
    }

    private function actingUser(int $ownerId): User
    {
        $user = new User;
        $user->forceFill(['id' => $ownerId]);

        return $user;
    }

    private function mediaUploads(): MediaUploadService
    {
        return $this->mediaUploads ?? app(MediaUploadService::class);
    }

    /**
     * A bulk run pushes hundreds of images owned by a handful of legacy accounts, and
     * the CDN caps uploads per user per minute. CdnMediaClient does not retry a 429, so
     * the run has to stay under the cap rather than discover it mid-import. Only real
     * uploads are paced: a reused asset and a local-disk write never leave the host.
     */
    private function pace(int $ownerId): void
    {
        if ($this->pacer === null) {
            $this->pacer = app(CdnMediaClient::class)->enabled()
                ? CdnUploadPacer::fromConfig()
                : new CdnUploadPacer(0);
        }

        $this->pacer->await($ownerId);
    }

    private function ownerExists(?int $ownerId): bool
    {
        if (! is_int($ownerId) || $ownerId <= 0) {
            return false;
        }

        if (array_key_exists($ownerId, $this->ownerExistsCache)) {
            return $this->ownerExistsCache[$ownerId];
        }

        return $this->ownerExistsCache[$ownerId] = User::query()->whereKey($ownerId)->exists();
    }

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    private function forgetMany(array $payload, array $keys): array
    {
        foreach ($keys as $key) {
            data_forget($payload, $key);
        }

        return $payload;
    }
}
