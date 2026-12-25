<?php

namespace App\Services\Profile;

use App\Jobs\DeleteMediaAsset;
use App\Models\MediaAsset;
use App\Models\Profile;
use App\Models\User;
use App\Services\Media\MediaUploadService;
use App\Support\ImageMemoryBudget;
use App\Support\MediaAssetReferences;
use App\Support\UploadPolicy;
use Illuminate\Database\Eloquent\ModelNotFoundException;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;

class ProfileAvatarService
{
    private const DISK = 'local';

    private const OUTPUT_SIZE = 512;

    private const OUTPUT_QUALITY = 86;

    private const PNG_COMPRESSION = 6;

    private const REQUIRED_GD_FUNCTIONS = [
        'imagecreatefromstring',
        'imagecreatetruecolor',
        'imagealphablending',
        'imagesavealpha',
        'imagecolorallocatealpha',
        'imagecolorallocate',
        'imagefill',
        'imagecopyresampled',
        'imagejpeg',
        'imagepng',
        'imagewebp',
        'imagedestroy',
    ];

    private const ALLOWED_MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/webp',
    ];

    public function __construct(
        private readonly MediaUploadService $mediaUploads,
    ) {}

    public function update(User $user, UploadedFile $file, array $crop): Profile
    {
        $image = $this->inspectImage($file);
        $normalizedCrop = $this->normalizeCrop($crop, $image['width'], $image['height']);
        $variant = $this->buildVariantPayload($file, $image, $normalizedCrop);
        $metadata = [
            'width' => $variant['width'],
            'height' => $variant['height'],
            'source_mime_type' => $image['mime'],
            'source_original_name' => $file->getClientOriginalName(),
            'crop' => $normalizedCrop,
        ];

        return $this->persistAvatar(
            $user,
            $file->getClientOriginalName(),
            $variant,
            $normalizedCrop,
            $metadata,
        );
    }

    public function updateFromBinary(
        User $user,
        string $binary,
        string $originalName = 'avatar',
        ?string $claimedMime = null,
        array $metadata = [],
    ): Profile {
        $image = $this->inspectBinaryImage($binary, $claimedMime);
        $crop = $this->defaultSquareCrop($image['width'], $image['height']);
        $variant = $this->buildVariantPayloadFromBinary($binary, $image, $crop);
        $baseMetadata = [
            'width' => $variant['width'],
            'height' => $variant['height'],
            'source_mime_type' => $image['mime'],
            'source_original_name' => $originalName,
            'crop' => $crop,
        ];

        return $this->persistAvatar(
            $user,
            $originalName,
            $variant,
            $crop,
            array_merge($baseMetadata, $metadata),
        );
    }

    public function delete(User $user): Profile
    {
        $profile = $this->ensureProfile($user);

        DB::transaction(function () use ($profile): void {
            $profile = $this->lockProfile($profile);
            $oldAvatarId = (int) ($profile->avatar_media_id ?? 0);

            $profile->forceFill([
                'avatar_media_id' => null,
                'avatar_crop' => null,
                'google_avatar_imported_at' => $profile->google_avatar_imported_at ?? now(),
            ])->save();

            if ($oldAvatarId > 0) {
                DB::afterCommit(static fn () => DeleteMediaAsset::dispatchSync($oldAvatarId));
            }
        });

        return $profile->fresh(['avatar', 'country']) ?? throw new ModelNotFoundException;
    }

    private function ensureProfile(User $user): Profile
    {
        $profile = $user->profile()->firstOrCreate(
            [],
            [
                'display_name' => $user->name,
            ],
        );

        if (! $profile instanceof Profile) {
            throw new ModelNotFoundException;
        }

        return $profile;
    }

    private function lockProfile(Profile $profile): Profile
    {
        return Profile::query()->lockForUpdate()->findOrFail($profile->getKey());
    }

    private function inspectImage(UploadedFile $file): array
    {
        $imageInfo = @getimagesize($file->getRealPath());
        if (! is_array($imageInfo) || ! isset($imageInfo['mime'])) {
            throw ValidationException::withMessages([
                'avatar' => __('profile.avatar_image_invalid'),
            ]);
        }

        $mime = (string) $imageInfo['mime'];
        if (! in_array($mime, self::ALLOWED_MIME_TYPES, true)) {
            throw ValidationException::withMessages([
                'avatar' => __('profile.avatar_invalid_type'),
            ]);
        }

        $this->assertDecodableDimensions((int) $imageInfo[0], (int) $imageInfo[1], (int) $file->getSize());

        return [
            'mime' => $mime,
            'width' => (int) $imageInfo[0],
            'height' => (int) $imageInfo[1],
        ];
    }

    private function inspectBinaryImage(string $binary, ?string $claimedMime = null): array
    {
        $imageInfo = @getimagesizefromstring($binary);

        if (! is_array($imageInfo) || ! isset($imageInfo['mime'])) {
            throw ValidationException::withMessages([
                'avatar' => __('profile.avatar_image_invalid'),
            ]);
        }

        $mime = (string) $imageInfo['mime'];
        $claimedMime = trim((string) $claimedMime);

        if ($claimedMime !== '' && Str::before($claimedMime, ';') !== $mime) {
            throw ValidationException::withMessages([
                'avatar' => __('profile.avatar_image_invalid'),
            ]);
        }

        if (! in_array($mime, self::ALLOWED_MIME_TYPES, true)) {
            throw ValidationException::withMessages([
                'avatar' => __('profile.avatar_invalid_type'),
            ]);
        }

        $this->assertDecodableDimensions((int) $imageInfo[0], (int) $imageInfo[1], strlen($binary));

        return [
            'mime' => $mime,
            'width' => (int) $imageInfo[0],
            'height' => (int) $imageInfo[1],
        ];
    }

    private function assertDecodableDimensions(int $width, int $height, int $bytes): void
    {
        if (! UploadPolicy::imageDimensionsWithinLimits($width, $height)
            || ($this->imageProcessingAvailable() && ! ImageMemoryBudget::decodeFits($width, $height, $bytes))) {
            throw ValidationException::withMessages([
                'avatar' => __('profile.avatar_image_invalid'),
            ]);
        }
    }

    private function normalizeCrop(array $crop, int $width, int $height): array
    {
        $sourceWidth = (int) round((float) ($crop['source_width'] ?? 0));
        $sourceHeight = (int) round((float) ($crop['source_height'] ?? 0));

        if ($sourceWidth !== $width || $sourceHeight !== $height) {
            throw ValidationException::withMessages([
                'avatar' => __('profile.avatar_image_invalid'),
            ]);
        }

        $size = (float) ($crop['size'] ?? 0);
        if ($size < 1) {
            throw ValidationException::withMessages([
                'avatar' => __('profile.avatar_crop_required'),
            ]);
        }

        $maxSize = (float) min($width, $height);
        $size = min($size, $maxSize);

        if ($size < 64) {
            throw ValidationException::withMessages([
                'avatar' => __('profile.avatar_too_small'),
            ]);
        }

        $x = max(0.0, min((float) ($crop['x'] ?? 0), max(0.0, $width - $size)));
        $y = max(0.0, min((float) ($crop['y'] ?? 0), max(0.0, $height - $size)));
        $zoom = max(1.0, min((float) ($crop['zoom'] ?? 1), 4.0));

        return [
            'x' => (int) round($x),
            'y' => (int) round($y),
            'size' => (int) round($size),
            'zoom' => round($zoom, 3),
            'source_width' => $width,
            'source_height' => $height,
            'output_size' => self::OUTPUT_SIZE,
        ];
    }

    private function buildVariantPayload(UploadedFile $file, array $image, array $crop): array
    {
        if ($this->imageProcessingAvailable()) {
            $outputMime = $this->outputMime($image['mime']);

            return [
                'binary' => $this->buildVariant($file, $outputMime, $crop),
                'mime' => $outputMime,
                'width' => self::OUTPUT_SIZE,
                'height' => self::OUTPUT_SIZE,
                'extension' => $this->extensionForMime($outputMime),
            ];
        }

        return $this->buildClientPreparedVariant($file, $image, $crop);
    }

    private function buildVariantPayloadFromBinary(string $binary, array $image, array $crop): array
    {
        if ($this->imageProcessingAvailable()) {
            $outputMime = $this->outputMime($image['mime']);

            return [
                'binary' => $this->buildBinaryVariant($binary, $outputMime, $crop),
                'mime' => $outputMime,
                'width' => self::OUTPUT_SIZE,
                'height' => self::OUTPUT_SIZE,
                'extension' => $this->extensionForMime($outputMime),
            ];
        }

        if (
            $image['width'] === self::OUTPUT_SIZE
            && $image['height'] === self::OUTPUT_SIZE
            && (int) $crop['x'] === 0
            && (int) $crop['y'] === 0
            && (int) $crop['size'] === self::OUTPUT_SIZE
        ) {
            return [
                'binary' => $binary,
                'mime' => $image['mime'],
                'width' => $image['width'],
                'height' => $image['height'],
                'extension' => $this->extensionForMime($image['mime']),
            ];
        }

        throw new RuntimeException('avatar_processing_unavailable');
    }

    private function buildVariant(UploadedFile $file, string $mime, array $crop): string
    {
        $source = $this->loadImageResource($file->getRealPath(), $mime);

        return $this->renderVariantFromResource($source, $mime, $crop);
    }

    private function buildBinaryVariant(string $binary, string $mime, array $crop): string
    {
        $source = $this->loadImageResourceFromBinary($binary, $mime);

        return $this->renderVariantFromResource($source, $mime, $crop);
    }

    private function renderVariantFromResource($source, string $mime, array $crop): string
    {
        $canvas = \imagecreatetruecolor(self::OUTPUT_SIZE, self::OUTPUT_SIZE);

        if (! $canvas) {
            \imagedestroy($source);

            throw new RuntimeException('avatar_canvas_create_failed');
        }

        if ($mime === 'image/jpeg') {
            \imagealphablending($canvas, true);
            $background = \imagecolorallocate($canvas, 255, 255, 255);
        } else {
            \imagealphablending($canvas, false);
            \imagesavealpha($canvas, true);
            $background = \imagecolorallocatealpha($canvas, 255, 255, 255, 127);
        }

        \imagefill($canvas, 0, 0, $background);

        $copied = \imagecopyresampled(
            $canvas,
            $source,
            0,
            0,
            (int) $crop['x'],
            (int) $crop['y'],
            self::OUTPUT_SIZE,
            self::OUTPUT_SIZE,
            (int) $crop['size'],
            (int) $crop['size'],
        );

        \imagedestroy($source);

        if (! $copied) {
            \imagedestroy($canvas);

            throw new RuntimeException('avatar_resample_failed');
        }

        \ob_start();
        $encoded = $this->encodeCanvas($canvas, $mime);
        $binary = \ob_get_clean();
        \imagedestroy($canvas);

        if (! $encoded || ! is_string($binary) || $binary === '') {
            throw new RuntimeException('avatar_encode_failed');
        }

        return $binary;
    }

    private function buildClientPreparedVariant(UploadedFile $file, array $image, array $crop): array
    {
        if (
            $image['width'] !== self::OUTPUT_SIZE
            || $image['height'] !== self::OUTPUT_SIZE
            || (int) $crop['x'] !== 0
            || (int) $crop['y'] !== 0
            || (int) $crop['size'] !== self::OUTPUT_SIZE
        ) {
            throw new RuntimeException('avatar_processing_unavailable');
        }

        $binary = @\file_get_contents($file->getRealPath());

        if (! is_string($binary) || $binary === '') {
            throw new RuntimeException('avatar_processing_unavailable');
        }

        return [
            'binary' => $binary,
            'mime' => $image['mime'],
            'width' => $image['width'],
            'height' => $image['height'],
            'extension' => $this->extensionForMime($image['mime']),
        ];
    }

    private function loadImageResource(string $path, string $mime)
    {
        if (! in_array($mime, self::ALLOWED_MIME_TYPES, true)) {
            throw ValidationException::withMessages([
                'avatar' => __('profile.avatar_invalid_type'),
            ]);
        }

        $binary = @\file_get_contents($path);
        $resource = is_string($binary) && $binary !== ''
            ? @\imagecreatefromstring($binary)
            : false;

        if (! $resource) {
            throw ValidationException::withMessages([
                'avatar' => __('profile.avatar_processing_failed'),
            ]);
        }

        return $resource;
    }

    private function loadImageResourceFromBinary(string $binary, string $mime)
    {
        if (! in_array($mime, self::ALLOWED_MIME_TYPES, true)) {
            throw ValidationException::withMessages([
                'avatar' => __('profile.avatar_invalid_type'),
            ]);
        }

        $resource = $binary !== ''
            ? @\imagecreatefromstring($binary)
            : false;

        if (! $resource) {
            throw ValidationException::withMessages([
                'avatar' => __('profile.avatar_processing_failed'),
            ]);
        }

        return $resource;
    }

    private function imageProcessingAvailable(): bool
    {
        foreach (self::REQUIRED_GD_FUNCTIONS as $function) {
            if (! \function_exists($function)) {
                return false;
            }
        }

        return true;
    }

    private function outputMime(string $mime): string
    {
        if (\function_exists('imagewebp')) {
            return 'image/webp';
        }

        return in_array($mime, self::ALLOWED_MIME_TYPES, true) ? $mime : 'image/png';
    }

    private function encodeCanvas($canvas, string $mime): bool
    {
        return match ($mime) {
            'image/jpeg' => \imagejpeg($canvas, null, self::OUTPUT_QUALITY),
            'image/png' => \imagepng($canvas, null, self::PNG_COMPRESSION),
            default => \imagewebp($canvas, null, self::OUTPUT_QUALITY),
        };
    }

    private function extensionForMime(string $mime): string
    {
        return match ($mime) {
            'image/jpeg' => 'jpg',
            'image/png' => 'png',
            default => 'webp',
        };
    }

    private function defaultSquareCrop(int $width, int $height): array
    {
        $size = min($width, $height);
        $x = (int) floor(max(0, $width - $size) / 2);
        $y = (int) floor(max(0, $height - $size) / 2);

        return [
            'x' => $x,
            'y' => $y,
            'size' => $size,
            'zoom' => 1.0,
            'source_width' => $width,
            'source_height' => $height,
            'output_size' => self::OUTPUT_SIZE,
        ];
    }

    private function avatarPath(User $user, string $extension): string
    {
        return sprintf(
            'avatars/%d/%s.%s',
            $user->getKey(),
            Str::uuid()->toString(),
            $extension,
        );
    }

    private function persistAvatar(
        User $user,
        string $originalName,
        array $variant,
        array $crop,
        array $metadata,
    ): Profile {
        $profile = $this->ensureProfile($user);
        $storedOriginalName = $this->replaceOriginalExtension($originalName, (string) $variant['extension']);
        $asset = $this->mediaUploads->storeBinary(
            refuseUnusable: true,
            user: $user,
            contents: $variant['binary'],
            originalName: $storedOriginalName,
            mimeType: $variant['mime'],
            kind: 'avatar',
            visibility: 'public',
            localStore: function () use ($user, $storedOriginalName, $variant, $metadata): MediaAsset {
                $path = $this->avatarPath($user, $variant['extension']);

                if (! Storage::disk(self::DISK)->put($path, $variant['binary'])) {
                    throw new RuntimeException('avatar_store_failed');
                }

                return MediaAsset::create([
                    'user_id' => $user->getKey(),
                    'disk' => self::DISK,
                    'path' => $path,
                    'original_name' => $storedOriginalName,
                    'mime_type' => $variant['mime'],
                    'size_bytes' => strlen($variant['binary']),
                    'kind' => 'avatar',
                    'metadata' => $metadata,
                ]);
            },
            metadata: $metadata,
        );

        try {
            return DB::transaction(function () use ($profile, $asset, $crop) {
                $profile = $this->lockProfile($profile);
                $oldAvatarId = (int) ($profile->avatar_media_id ?? 0);

                $profile->forceFill([
                    'avatar_media_id' => $asset->getKey(),
                    'avatar_crop' => $crop,
                ])->save();

                if ($oldAvatarId > 0 && $oldAvatarId !== $asset->getKey()) {
                    DB::afterCommit(static fn () => DeleteMediaAsset::dispatchSync($oldAvatarId));
                }

                return $profile->fresh(['avatar', 'country']) ?? throw new ModelNotFoundException;
            });
        } catch (\Throwable $e) {
            MediaAssetReferences::purge(
                $asset,
                fn (MediaAsset $row) => $this->mediaUploads->deleteAssetFile($row),
                withOtherColumns: true,
            );

            throw $e;
        }
    }

    private function replaceOriginalExtension(string $originalName, string $extension): string
    {
        $trimmed = trim($originalName);
        $baseName = pathinfo($trimmed !== '' ? $trimmed : 'avatar', PATHINFO_FILENAME);
        $safeBase = trim($baseName) !== '' ? $baseName : 'avatar';

        return $safeBase.'.'.$extension;
    }
}
