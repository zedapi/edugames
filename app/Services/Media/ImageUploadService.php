<?php

namespace App\Services\Media;

use App\Models\MediaAsset;
use App\Models\User;
use App\Support\UploadPolicy;
use Closure;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Str;
use RuntimeException;

class ImageUploadService
{
    private const WEBP_QUALITIES = [84, 80, 76];

    private const ALLOCATOR_PAGE_BYTES = 4096;

    private const WEBP_OPTIMIZABLE_MIME_TYPES = [
        'image/jpeg',
        'image/png',
        'image/bmp',
        'image/x-ms-bmp',
    ];

    public function __construct(
        private readonly MediaUploadService $mediaUploads,
    ) {}

    public function storeUploadedImage(
        User $user,
        UploadedFile $file,
        string $kind,
        string $visibility,
        Closure $localStore,
        array $metadata = [],
        bool $refuseUnusable = false,
    ): MediaAsset {
        $payload = $this->prepareUploadedImage($file, $metadata);

        return $this->mediaUploads->storeBinary(
            user: $user,
            contents: $payload['binary'],
            originalName: $payload['original_name'],
            mimeType: $payload['mime_type'],
            kind: $kind,
            visibility: $visibility,
            localStore: fn () => $localStore($payload),
            metadata: $payload['metadata'],
            refuseUnusable: $refuseUnusable,
        );
    }

    /**
     * @return array{
     *     binary:string,
     *     mime_type:string,
     *     original_name:string,
     *     size_bytes:int,
     *     extension:string,
     *     metadata:array<string, mixed>
     * }
     */
    public function prepareUploadedImage(UploadedFile $file, array $metadata = []): array
    {
        $binary = @file_get_contents($file->getRealPath());

        if (! is_string($binary) || $binary === '') {
            throw new RuntimeException('image_upload_read_failed');
        }

        $imageInfo = @getimagesizefromstring($binary);
        $detectedMime = is_array($imageInfo) && isset($imageInfo['mime'])
            ? $this->normalizeMime((string) $imageInfo['mime'])
            : $this->normalizeMime($file->getMimeType() ?: $file->getClientMimeType() ?: 'application/octet-stream');

        $width = is_array($imageInfo) ? (int) ($imageInfo[0] ?? 0) : 0;
        $height = is_array($imageInfo) ? (int) ($imageInfo[1] ?? 0) : 0;

        if (! UploadPolicy::imageDimensionsWithinLimits($width, $height)) {
            throw new RuntimeException('image_dimensions_too_large');
        }

        $optimizedBinary = $this->optimizeToWebp($binary, $detectedMime, $width, $height);
        $isOptimized = $optimizedBinary !== null && strlen($optimizedBinary) < strlen($binary);
        $contents = $isOptimized ? $optimizedBinary : $binary;
        $mimeType = $isOptimized ? 'image/webp' : $detectedMime;
        $originalName = $isOptimized
            ? $this->replaceExtension($file->getClientOriginalName(), 'webp')
            : $file->getClientOriginalName();

        return [
            'binary' => $contents,
            'mime_type' => $mimeType,
            'original_name' => Str::limit($originalName, 180, ''),
            'size_bytes' => strlen($contents),
            'extension' => UploadPolicy::safeImageExtension($mimeType, pathinfo($originalName, PATHINFO_EXTENSION)),
            'metadata' => array_merge($metadata, array_filter([
                'width' => $width > 0 ? $width : null,
                'height' => $height > 0 ? $height : null,
                'source_mime_type' => $detectedMime !== '' ? $detectedMime : null,
                'source_original_name' => $file->getClientOriginalName() !== '' ? $file->getClientOriginalName() : null,
                'optimized_to_webp' => $isOptimized,
                'source_size_bytes' => strlen($binary),
            ], static fn (mixed $value): bool => $value !== null)),
        ];
    }

    private function optimizeToWebp(string $binary, string $mimeType, int $width, int $height): ?string
    {
        if (! function_exists('imagewebp') || ! function_exists('imagecreatefromstring')) {
            return null;
        }

        if (
            $mimeType === 'image/webp'
            || ! in_array($mimeType, self::WEBP_OPTIMIZABLE_MIME_TYPES, true)
        ) {
            return null;
        }

        if (! $this->decodeFitsInMemory($width, $height, strlen($binary))) {
            return null;
        }

        $canvas = @imagecreatefromstring($binary);

        if (! $canvas) {
            return null;
        }

        if (! imageistruecolor($canvas) && ! @imagepalettetotruecolor($canvas)) {
            imagedestroy($canvas);

            return null;
        }

        $bestBinary = null;
        $bestSize = PHP_INT_MAX;

        foreach (self::WEBP_QUALITIES as $quality) {
            ob_start();
            $encoded = @imagewebp($canvas, null, $quality);
            $candidate = ob_get_clean();

            if (! $encoded || ! is_string($candidate) || $candidate === '') {
                continue;
            }

            $candidateSize = strlen($candidate);

            if ($candidateSize < $bestSize) {
                $bestBinary = $candidate;
                $bestSize = $candidateSize;
            }
        }

        imagedestroy($canvas);

        return $bestBinary;
    }

    private function decodeFitsInMemory(int $width, int $height, int $binaryBytes): bool
    {
        if ($width <= 0 || $height <= 0) {
            return false;
        }

        $limit = $this->memoryLimitBytes();

        if ($limit === null) {
            return true;
        }

        $needed = $height * ($this->pageRounded(4 * $width) + $this->pageRounded($width) + 8)
            + 4 * $width * $height
            + 2 * $binaryBytes;

        return memory_get_usage(true) + $needed < $limit;
    }

    private function pageRounded(int $bytes): int
    {
        return (int) ceil($bytes / self::ALLOCATOR_PAGE_BYTES) * self::ALLOCATOR_PAGE_BYTES;
    }

    private function memoryLimitBytes(): ?int
    {
        return self::parseMemoryLimit((string) ini_get('memory_limit'));
    }

    private static function parseMemoryLimit(string $setting): ?int
    {
        $limit = @ini_parse_quantity($setting);

        return $limit > 0 ? $limit : null;
    }

    private function replaceExtension(string $filename, string $extension): string
    {
        $trimmed = trim($filename);
        $baseName = pathinfo($trimmed !== '' ? $trimmed : 'image', PATHINFO_FILENAME);
        $safeBase = trim($baseName) !== '' ? $baseName : 'image';

        return $safeBase.'.'.$extension;
    }

    private function normalizeMime(?string $mimeType): string
    {
        return strtolower(trim((string) explode(';', (string) $mimeType)[0]));
    }
}
