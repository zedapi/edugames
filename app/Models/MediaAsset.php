<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property int|null $user_id
 * @property string $uuid
 * @property string $disk
 * @property string $path
 * @property string $original_name
 * @property string $mime_type
 * @property int $size_bytes
 * @property string $kind
 * @property array<string, mixed>|null $metadata
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read User|null $user
 */
class MediaAsset extends Model
{
    use SoftDeletes;

    /**
     * Question-image authorization is resolved from whichever row references the
     * asset, and that lookup is cached. Every model that can hold or drop such a
     * reference must drop this key on write, or a detached image keeps being served
     * for the rest of the TTL.
     */
    public static function questionImageReferenceCacheKey(int|string|null $assetId): string
    {
        return 'media.qimg.v2.'.$assetId;
    }

    public static function forgetQuestionImageReference(int|string|null ...$assetIds): void
    {
        foreach ($assetIds as $assetId) {
            if ($assetId === null || $assetId === '') {
                continue;
            }

            Cache::forget(self::questionImageReferenceCacheKey($assetId));
        }
    }

    protected $fillable = [
        'uuid',
        'user_id',
        'disk',
        'path',
        'original_name',
        'mime_type',
        'size_bytes',
        'kind',
        'metadata',
    ];

    protected function casts(): array
    {
        return ['metadata' => 'array'];
    }

    protected static function booted(): void
    {
        static::creating(function (self $asset): void {
            if (! $asset->uuid) {
                $asset->uuid = (string) Str::uuid();
            }
        });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * A human-friendly display name for the asset.
     *
     * Normal uploads store the client's original filename in `original_name`,
     * which is friendly. Legacy-imported assets stored the old hashed storage
     * filename (e.g. "6988d4413ad99_1770574913.jpg") there instead — that hash
     * must never be surfaced to users, so it is blanked and callers fall back
     * to their own context label (question prompt, set title, etc.).
     */
    public function displayName(): string
    {
        $name = trim((string) $this->original_name);

        if ($name === '' || $this->looksLikeLegacyStorageName($name)) {
            return '';
        }

        return $name;
    }

    private function looksLikeLegacyStorageName(string $name): bool
    {
        return (bool) preg_match('/^[0-9a-f]{12,}_\d{9,}\.[a-z0-9]{2,5}$/i', $name);
    }
}
