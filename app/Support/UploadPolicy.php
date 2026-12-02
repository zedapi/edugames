<?php

namespace App\Support;

use Closure;
use Illuminate\Http\UploadedFile;

class UploadPolicy
{
    public const IMAGE_MAX_KB_ENV = 'UPLOAD_IMAGE_MAX_KB';

    public const DEFAULT_IMAGE_MAX_KB = 10240;

    /**
     * Hard ceiling for the admin-managed image limit (Settings -> Limits).
     * The CDN rejects images over 10 MB (413 file_too_large), so a higher local
     * limit would only let uploads fail later with a worse error.
     */
    public const MAX_IMAGE_MAX_KB = 10240;

    /**
     * Decode ceilings, enforced from the declared header dimensions BEFORE any
     * full decode, so a small "decompression bomb" that declares enormous
     * dimensions cannot exhaust memory during GD/imagick processing.
     *
     * Both sit at or below the CDN's own ceiling (8000 px, 64 MP), so an image
     * this guard accepts is never refused later as an opaque upload failure.
     */
    public const MAX_IMAGE_DIMENSION = 8000;

    public const MAX_IMAGE_PIXELS = 40_000_000;

    /**
     * Whether declared image dimensions are safe to decode. Unknown (0) sizes
     * pass — the mime/format checks own that case; this guard only rejects
     * dimensions we can positively read as oversized.
     */
    public static function imageDimensionsWithinLimits(int $width, int $height): bool
    {
        if ($width <= 0 || $height <= 0) {
            return true;
        }

        if ($width > self::MAX_IMAGE_DIMENSION || $height > self::MAX_IMAGE_DIMENSION) {
            return false;
        }

        return ($width * $height) <= self::MAX_IMAGE_PIXELS;
    }

    public static function configuredImageMaxKb(): int
    {
        $value = config('attachments.image_max_kb');

        if (is_string($value)) {
            $value = trim($value);
        }

        if (is_numeric($value)) {
            return min(max(1, (int) $value), self::MAX_IMAGE_MAX_KB);
        }

        return self::DEFAULT_IMAGE_MAX_KB;
    }

    public static function sizeLabel(int $maxKb): string
    {
        if ($maxKb >= 1024 && $maxKb % 1024 === 0) {
            return ((string) ($maxKb / 1024)).' MB';
        }

        return $maxKb.' KB';
    }

    /**
     * MIME types safe to serve back as user-facing images.
     *
     * @return array<int, string>
     */
    public static function displayImageMimetypes(): array
    {
        return [
            'image/jpeg',
            'image/png',
            'image/webp',
            'image/gif',
            'image/bmp',
            'image/x-ms-bmp',
            'image/tiff',
            'image/avif',
            'image/avif-sequence',
            'image/x-icon',
            'image/vnd.microsoft.icon',
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function displayImageAccept(): array
    {
        return array_merge(
            [
                '.jpg',
                '.jpeg',
                '.png',
                '.webp',
                '.gif',
                '.bmp',
                '.tiff',
                '.tif',
                '.avif',
                '.ico',
            ],
            self::displayImageMimetypes(),
        );
    }

    /**
     * @return array<int, string>
     */
    public static function attachmentExtensions(bool $allowZip = false): array
    {
        $extensions = [
            'jpg',
            'jpeg',
            'png',
            'webp',
            'gif',
            'bmp',
            'tiff',
            'tif',
            'avif',
            'ico',
            'pdf',
            'doc',
            'docx',
            'xls',
            'xlsx',
            'ppt',
            'pptx',
            'txt',
            'csv',
        ];

        if ($allowZip) {
            $extensions[] = 'zip';
        }

        return $extensions;
    }

    /**
     * @return array<int, string>
     */
    public static function attachmentMimetypes(bool $allowZip = false): array
    {
        $mimetypes = [
            ...self::displayImageMimetypes(),
            'application/pdf',
            'application/msword',
            'application/vnd.ms-excel',
            'application/vnd.ms-powerpoint',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation',
            'text/plain',
            'text/csv',
            'application/csv',
        ];

        if ($allowZip) {
            $mimetypes = [
                ...$mimetypes,
                'application/zip',
                'application/x-zip',
                'application/x-zip-compressed',
            ];
        }

        return array_values(array_unique($mimetypes));
    }

    /**
     * @return array<int, string>
     */
    public static function attachmentAccept(bool $allowZip = false): array
    {
        return array_merge(
            array_map(
                static fn (string $extension): string => '.'.$extension,
                self::attachmentExtensions($allowZip),
            ),
            self::attachmentMimetypes($allowZip),
        );
    }

    /**
     * @param  array<int, string>  $mimetypes
     * @return array<int, mixed>
     */
    public static function imageRules(
        int $maxKb,
        array $mimetypes,
        int $maxWidth = 0,
        int $maxHeight = 0,
        bool $required = false,
    ): array {
        $rules = [
            $required ? 'required' : 'nullable',
            'file',
            'max:'.$maxKb,
        ];

        if ($mimetypes !== []) {
            $rules[] = 'mimetypes:'.implode(',', $mimetypes);
        }

        $rules[] = self::inspectableImageRule($mimetypes);

        if ($maxWidth > 0 && $maxHeight > 0) {
            $rules[] = 'dimensions:max_width='.$maxWidth.',max_height='.$maxHeight;
        }

        return $rules;
    }

    public static function safeImageExtension(?string $mimeType, ?string $originalExtension = null): string
    {
        $mime = self::normalizeMime($mimeType);
        $original = self::sanitizeExtension($originalExtension);

        return match ($mime) {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/webp' => 'webp',
            'image/gif' => 'gif',
            'image/bmp', 'image/x-ms-bmp' => 'bmp',
            'image/tiff' => $original === 'tif' ? 'tif' : 'tiff',
            'image/avif', 'image/avif-sequence' => 'avif',
            'image/x-icon', 'image/vnd.microsoft.icon' => 'ico',
            default => in_array($original, ['jpg', 'jpeg', 'png', 'webp', 'gif', 'bmp', 'tiff', 'tif', 'avif', 'ico'], true)
                ? $original
                : 'jpg',
        };
    }

    /**
     * @param  array<int, string>  $mimetypes
     */
    private static function inspectableImageRule(array $mimetypes): Closure
    {
        $allowed = array_map(
            static fn (string $mime): string => self::normalizeMime($mime),
            $mimetypes,
        );

        return static function (string $attribute, mixed $value, Closure $fail) use ($allowed): void {
            if (! $value instanceof UploadedFile || ! $value->isValid()) {
                return;
            }

            $imageInfo = @getimagesize($value->getRealPath());

            if (! is_array($imageInfo) || ! isset($imageInfo['mime'])) {
                $fail(__('validation.image', ['attribute' => self::humanizeAttribute($attribute)]));

                return;
            }

            $detectedMime = self::normalizeMime((string) $imageInfo['mime']);

            if ($allowed !== [] && ! in_array($detectedMime, $allowed, true)) {
                $fail(__('validation.mimetypes', [
                    'attribute' => self::humanizeAttribute($attribute),
                    'values' => implode(', ', $allowed),
                ]));
            }
        };
    }

    private static function normalizeMime(?string $mime): string
    {
        return strtolower(trim((string) explode(';', (string) $mime)[0]));
    }

    private static function sanitizeExtension(?string $extension): string
    {
        return strtolower(preg_replace('/[^a-z0-9]/i', '', (string) $extension) ?? '');
    }

    private static function humanizeAttribute(string $attribute): string
    {
        return str_replace(['.', '_'], ' ', $attribute);
    }
}
