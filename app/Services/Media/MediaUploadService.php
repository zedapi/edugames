<?php

namespace App\Services\Media;

use App\Jobs\DeleteCdnObject;
use App\Models\MediaAsset;
use App\Models\User;
use App\Support\CdnAssetMetadata;
use App\Support\MediaAssetUrl;
use App\Support\SafeExternalFailure;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class MediaUploadService
{
    public function __construct(
        private readonly CdnMediaClient $cdn,
    ) {}

    public function storeUploadedFile(
        User $user,
        UploadedFile $file,
        string $kind,
        string $visibility,
        Closure $localStore,
        array $metadata = [],
        bool $refuseUnusable = false,
    ): MediaAsset {
        if (! $this->cdn->enabled()) {
            $this->ensureCdnIsNotRequired($kind, $visibility);

            return $localStore();
        }

        $refusal = null;

        try {
            $data = $this->waitForReady($this->cdn->uploadFile($file, $user, $visibility), $user);
            $refusal = $this->refusalFor($data, $refuseUnusable, $kind);

            $asset = $this->createAssetFromCdnData(
                user: $user,
                data: $data,
                kind: $kind,
                originalName: $file->getClientOriginalName(),
                sizeBytes: (int) $file->getSize(),
                metadata: $metadata,
                refused: $refusal !== null,
            );

            if ($refusal === null) {
                return $asset;
            }

            $this->discardRefused($asset, $refusal);
        } catch (CdnMediaRefused $e) {
            // A refusal is the answer, never an outage: it must not be rewritten as one, and it
            // must not fall back to the local disk.
            throw $e;
        } catch (Throwable $e) {
            Log::warning('cdn media upload failed', [
                'user_id' => $user->getKey(),
                'kind' => $kind,
                'visibility' => $visibility,
                ...SafeExternalFailure::context($e),
            ]);

            if ((bool) config('edugames.media.cdn.fail_open', false)) {
                return $localStore();
            }

            throw $this->uploadFailure($e);
        }

        throw $refusal;
    }

    public function storeBinary(
        User $user,
        string $contents,
        string $originalName,
        ?string $mimeType,
        string $kind,
        string $visibility,
        Closure $localStore,
        array $metadata = [],
        bool $refuseUnusable = false,
    ): MediaAsset {
        if (! $this->cdn->enabled()) {
            $this->ensureCdnIsNotRequired($kind, $visibility);

            return $localStore();
        }

        $refusal = null;

        try {
            $data = $this->waitForReady(
                $this->cdn->uploadContents($contents, $originalName, $mimeType, $user, $visibility),
                $user,
            );
            $refusal = $this->refusalFor($data, $refuseUnusable, $kind);

            $asset = $this->createAssetFromCdnData(
                user: $user,
                data: $data,
                kind: $kind,
                originalName: $originalName,
                sizeBytes: strlen($contents),
                metadata: $metadata,
                refused: $refusal !== null,
            );

            if ($refusal === null) {
                return $asset;
            }

            $this->discardRefused($asset, $refusal);
        } catch (CdnMediaRefused $e) {
            throw $e;
        } catch (Throwable $e) {
            Log::warning('cdn media binary upload failed', [
                'user_id' => $user->getKey(),
                'kind' => $kind,
                'visibility' => $visibility,
                ...SafeExternalFailure::context($e),
            ]);

            if ((bool) config('edugames.media.cdn.fail_open', false)) {
                return $localStore();
            }

            throw $this->uploadFailure($e);
        }

        throw $refusal;
    }

    /**
     * Moves an already-stored disk-backed asset onto the CDN and rewrites the row
     * in place.
     *
     * The row keeps its own id and uuid: every foreign key points at the id, and the
     * uuid is the public lookup key in already-issued image URLs and saved builder
     * drafts. The CDN's uuid lives in metadata.cdn.uuid, which is what every read
     * path resolves anyway.
     *
     * The local file is left where it is; it becomes unreferenced and is swept by
     * media:prune-orphans once it is older than that command's minimum age.
     */
    public function migrateAssetToCdn(MediaAsset $asset, User $owner, string $visibility): MediaAsset
    {
        if (! $this->cdn->enabled()) {
            throw new RuntimeException('cdn_media_not_configured');
        }

        if ($this->isCdnBacked($asset)) {
            return $asset;
        }

        $disk = (string) $asset->disk;
        $path = (string) $asset->path;

        if ($disk === '' || $path === '' || ! Storage::disk($disk)->exists($path)) {
            throw new RuntimeException('cdn_media_source_missing');
        }

        $contents = (string) Storage::disk($disk)->get($path);

        $data = $this->waitForReady(
            $this->cdn->uploadContents(
                $contents,
                (string) ($asset->original_name ?? basename($path)),
                $asset->mime_type,
                $owner,
                $visibility,
            ),
            $owner,
        );

        $uuid = (string) ($data['uuid'] ?? '');

        if (! Str::isUuid($uuid)) {
            throw new RuntimeException('cdn_media_invalid_uuid');
        }

        $reason = MediaAssetUrl::cdnTerminalUnusable($data);

        if ($reason !== null) {
            // The row keeps its working local file: rewriting it to a CDN state nothing can
            // serve would replace a usable picture with a dead one.
            throw new CdnMediaRefused($reason, $uuid);
        }

        $metadata = (array) ($asset->metadata ?? []);
        $metadata['cdn'] = CdnAssetMetadata::project(
            array_merge($data, ['uuid' => $uuid]),
            (array) ($metadata['cdn'] ?? []),
        );

        $asset->forceFill([
            'disk' => 'cdn',
            'path' => 'cdn/'.$uuid,
            'mime_type' => (string) ($data['detected_mime_type'] ?? $data['mime_type'] ?? $asset->mime_type),
            'size_bytes' => (int) ($data['size'] ?? strlen($contents)),
            'metadata' => $metadata,
        ])->save();

        return $asset;
    }

    /**
     * The asset's stored CDN projection, refreshed from the CDN once. The webhook is switched off
     * on the CDN today, and the scheduled reconciler only reaches rows older than two minutes, so
     * a freshly uploaded `processing` row changes only when something asks for it.
     */
    public function refreshCdnState(MediaAsset $asset): MediaAsset
    {
        if (! $this->isCdnBacked($asset) || ! $this->cdn->enabled()) {
            return $asset;
        }

        try {
            $data = $this->cdn->fetchAsset($asset);
        } catch (Throwable $e) {
            Log::warning('cdn media state read failed', [
                'media_id' => $asset->getKey(),
                ...SafeExternalFailure::context($e),
            ]);

            return $asset;
        }

        if ($data === []) {
            return $asset;
        }

        return CdnAssetMetadata::store($asset, $data);
    }

    /**
     * `$keepBlocked` is the default because the ordinary callers — replace, discard, the temporary
     * prune — must leave a takedown for an operator to undo, and this client signs its deletes
     * with `media.admin`. An erasure the account itself asked for passes `false`: nothing of that
     * account may stay behind.
     */
    public function deleteAssetFile(MediaAsset $asset, bool $keepBlocked = true): void
    {
        if ($this->isCdnBacked($asset)) {
            if ($keepBlocked && MediaAssetUrl::cdnTerminalUnusable((array) data_get($asset->metadata, 'cdn')) === 'blocked') {
                Log::info('cdn media delete skipped for a blocked asset', [
                    'media_id' => $asset->getKey(),
                ]);

                return;
            }

            if ($this->cdn->enabled()) {
                try {
                    $this->cdn->delete($asset);

                    return;
                } catch (Throwable $e) {
                    Log::warning('cdn media delete failed', [
                        'media_id' => $asset->getKey(),
                        'user_id' => $asset->user_id,
                        'exception' => $e::class,
                    ]);
                }
            }

            $this->queueCdnDelete($asset, $keepBlocked);

            return;
        }

        if ($asset->disk !== '' && $asset->path !== '') {
            Storage::disk($asset->disk)->delete($asset->path);
        }
    }

    public function usesCdn(): bool
    {
        return $this->cdn->enabled();
    }

    public function isCdnBacked(?MediaAsset $asset): bool
    {
        return $asset instanceof MediaAsset
            && is_string(data_get($asset->metadata, 'cdn.uuid'))
            && (string) $asset->disk === 'cdn';
    }

    private function queueCdnDelete(MediaAsset $asset, bool $keepBlocked): void
    {
        $uuid = $this->cdn->cdnUuid($asset);

        if ($uuid === null) {
            return;
        }

        try {
            DeleteCdnObject::dispatch($uuid, (int) $asset->user_id, $keepBlocked)
                ->delay(60)
                ->afterCommit();
        } catch (Throwable $e) {
            Log::warning('cdn media delete retry not queued', [
                'cdn_uuid' => $uuid,
                'exception' => $e::class,
            ]);
        }
    }

    private function uploadFailure(Throwable $e): RuntimeException
    {
        if ($e instanceof CdnMediaException) {
            return new RuntimeException('cdn_media_upload_failed', $e->getCode(), $e);
        }

        return new RuntimeException('cdn_media_upload_failed');
    }

    private function ensureCdnIsNotRequired(string $kind, string $visibility): void
    {
        if (! (bool) config('edugames.media.cdn.enabled', false)) {
            return;
        }

        Log::error('cdn media enabled but not configured', [
            'kind' => $kind,
            'visibility' => $visibility,
            'internal_url_set' => trim((string) config('edugames.media.cdn.internal_url')) !== '',
            'hmac_secret_set' => trim((string) config('edugames.media.cdn.hmac_secret')) !== '',
        ]);

        throw new RuntimeException('cdn_media_not_configured');
    }

    private function createAssetFromCdnData(
        User $user,
        array $data,
        string $kind,
        string $originalName,
        int $sizeBytes,
        array $metadata,
        bool $refused = false,
    ): MediaAsset {
        $uuid = (string) ($data['uuid'] ?? '');

        if (! Str::isUuid($uuid)) {
            throw new RuntimeException('cdn_media_invalid_uuid');
        }

        return MediaAsset::query()->create([
            'uuid' => $uuid,
            'user_id' => $user->getKey(),
            'disk' => 'cdn',
            'path' => 'cdn/'.$uuid,
            'original_name' => Str::limit($originalName, 180, ''),
            'mime_type' => (string) ($data['detected_mime_type'] ?? $data['mime_type'] ?? 'application/octet-stream'),
            'size_bytes' => (int) ($data['size'] ?? $sizeBytes),
            'kind' => $kind,
            'metadata' => array_merge($metadata, array_filter([
                'cdn' => CdnAssetMetadata::project(array_merge($data, ['uuid' => $uuid])),
                // The row is kept so an operator who lifts a false-positive block restores the
                // upload instead of asking for it again; no save may reference it (O-265).
                'refused' => $refused ?: null,
            ])),
        ]);
    }

    private function waitForReady(array $data, User $user): array
    {
        $uuid = (string) ($data['uuid'] ?? '');
        $attempts = max(0, (int) config('edugames.media.cdn.poll_ready_attempts', 0));
        $sleepMs = max(50, (int) config('edugames.media.cdn.poll_ready_sleep_ms', 250));

        if ($uuid === '' || $attempts === 0 || ($data['status'] ?? null) === 'ready') {
            return $data;
        }

        // A state no poll can improve ends the wait: moderation answers in well under a second,
        // so polling a blocked asset to the end of the ladder only delays the refusal.
        if (MediaAssetUrl::cdnTerminalUnusable($data) !== null) {
            return $data;
        }

        $budget = app(CdnTimeBudget::class);

        for ($i = 0; $i < $attempts; $i++) {
            $budget->pause($sleepMs);

            try {
                $fresh = $this->cdn->fetch($uuid, $user);
            } catch (CdnMediaException $e) {
                if ($budget->spent()) {
                    return $data;
                }

                throw $e;
            }

            if (($fresh['status'] ?? null) === 'ready') {
                return $fresh;
            }

            $data = array_merge($data, $fresh);

            if (MediaAssetUrl::cdnTerminalUnusable($data) !== null) {
                return $data;
            }
        }

        return $data;
    }

    /**
     * Only a moderation block is kept: an operator may lift it, and the row is what a support
     * ticket quoting the reference is looked up by (O-265). Infected, undecodable and deleted
     * bytes are nobody's to restore, so the object and its row go.
     */
    private function discardRefused(MediaAsset $asset, CdnMediaRefused $refusal): void
    {
        if ($refusal->reason === 'blocked') {
            return;
        }

        $this->deleteAssetFile($asset);
        $asset->forceDelete();
    }

    /**
     * The refusal is raised outside the `catch (Throwable)` of the two store methods: inside it,
     * `uploadFailure()` would rewrite it as a generic failure and every caller would answer 503.
     */
    private function refusalFor(array $data, bool $refuseUnusable, string $kind = ''): ?CdnMediaRefused
    {
        if (! $refuseUnusable) {
            return null;
        }

        $reason = MediaAssetUrl::cdnTerminalUnusable($data);

        return $reason === null
            ? null
            : new CdnMediaRefused($reason, (string) ($data['uuid'] ?? '') ?: null, $kind);
    }
}
