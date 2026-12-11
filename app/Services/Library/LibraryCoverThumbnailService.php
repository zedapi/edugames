<?php

namespace App\Services\Library;

use App\Models\MediaAsset;
use App\Services\Media\CdnMediaClient;
use App\Support\MediaAssetUrl;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

class LibraryCoverThumbnailService
{
    private const CACHE_SECONDS = 86400;

    private const MAX_BYTES = 8388608;

    private const MAX_PIXELS = 20000000;

    private const MAX_THUMBNAIL_BYTES = 15000;

    private const FETCH_SECONDS = 15;

    private const READ_TIMEOUT_SECONDS = 2;

    private const ENCODE_ALLOWANCE_SECONDS = 30;

    private const LOCK_WAIT_SECONDS = 20;

    public function __construct(private readonly LibraryCoverUrlService $urls) {}

    public function render(MediaAsset $asset, int $width): ?string
    {
        if ($width !== 192 || ! function_exists('imagewebp') || ! MediaAssetUrl::isCdnBacked($asset) || ! MediaAssetUrl::cdnAssetIsServable($asset)) {
            return null;
        }
        $key = 'library:cover:thumbnail:v1:'.$asset->uuid.':'.$width;
        $cached = Cache::get($key);
        if (is_string($cached)) {
            return $cached;
        }
        $mintBudget = CdnMediaClient::requestTimeBudgetSeconds();
        if ($mintBudget === null) {
            Log::warning('library.cover.thumbnail_unbounded_cdn_timeout');

            return null;
        }

        try {
            $lockSeconds = $mintBudget + self::FETCH_SECONDS + self::READ_TIMEOUT_SECONDS + self::ENCODE_ALLOWANCE_SECONDS;

            return Cache::lock($key.':lock', $lockSeconds)->block(self::LOCK_WAIT_SECONDS, function () use ($key, $asset, $width): ?string {
                $cached = Cache::get($key);
                if (is_string($cached)) {
                    return $cached;
                }
                $url = $this->urls->forAsset($asset);
                if (! $this->isTrustedUrl($url)) {
                    return null;
                }
                $fetchDeadline = $this->monotonicNanoseconds() + self::FETCH_SECONDS * 1_000_000_000;
                $response = Http::timeout(self::FETCH_SECONDS)->withOptions([
                    'stream' => true,
                    'read_timeout' => self::READ_TIMEOUT_SECONDS,
                    'allow_redirects' => false,
                ])->get($url);
                if ($this->monotonicNanoseconds() >= $fetchDeadline || ! $response->successful() || (int) $response->header('Content-Length') > self::MAX_BYTES) {
                    return null;
                }
                $stream = $response->toPsrResponse()->getBody();
                $binary = '';
                while (! $stream->eof() && strlen($binary) <= self::MAX_BYTES) {
                    if ($this->monotonicNanoseconds() >= $fetchDeadline) {
                        return null;
                    }
                    $part = $stream->read(min(65536, self::MAX_BYTES + 1 - strlen($binary)));
                    if ($this->monotonicNanoseconds() >= $fetchDeadline) {
                        return null;
                    }
                    if ($part === '') {
                        break;
                    }
                    $binary .= $part;
                }
                if (strlen($binary) > self::MAX_BYTES) {
                    return null;
                }
                $info = @getimagesizefromstring($binary);
                if ($info === false || $info[0] < 1 || $info[1] < 1 || $info[0] > 8192 || $info[1] > 8192 || $info[0] * $info[1] > self::MAX_PIXELS || ! in_array($info['mime'], ['image/jpeg', 'image/png', 'image/webp'], true)) {
                    return null;
                }
                if (! $this->decodeFitsInMemory($info[0], $info[1], strlen($binary))) {
                    Log::warning('library.cover.thumbnail_too_large', ['width' => $info[0], 'height' => $info[1]]);

                    return null;
                }
                $source = @imagecreatefromstring($binary);
                if ($source === false) {
                    return null;
                }
                try {
                    $result = $this->encode($source, $info[0], $info[1], $width);
                } finally {
                    imagedestroy($source);
                }
                if ($result === null) {
                    return null;
                }
                Cache::put($key, $result, self::CACHE_SECONDS);

                return $result;
            });
        } catch (Throwable $exception) {
            Log::warning('library.cover.thumbnail_failed', ['exception' => $exception::class]);

            return null;
        }
    }

    protected function monotonicNanoseconds(): int|float
    {
        return hrtime(true);
    }

    /**
     * MAX_PIXELS alone is not a memory bound: a 20 MP truecolor decode allocates about
     * 80 MB, which a fatal error no `catch` can turn into the intended 404. Same
     * arithmetic as `ImageUploadService::decodeFitsInMemory()`.
     */
    private function decodeFitsInMemory(int $width, int $height, int $binaryBytes): bool
    {
        $limit = @ini_parse_quantity((string) ini_get('memory_limit'));
        if ($limit <= 0) {
            return true;
        }

        return memory_get_usage(true) + 8 * $width * $height + 2 * $binaryBytes < $limit;
    }

    private function encode(\GdImage $source, int $sourceWidth, int $sourceHeight, int $width): ?string
    {
        $maxHeight = $width * 2;
        do {
            $scale = min($width / $sourceWidth, $maxHeight / $sourceHeight);
            $scaledWidth = max(1, (int) round($sourceWidth * $scale));
            $height = max(1, (int) round($sourceHeight * $scale));
            $target = imagecreatetruecolor($width, $height);
            if ($target === false) {
                return null;
            }
            try {
                imagealphablending($target, false);
                imagesavealpha($target, true);
                imagefill($target, 0, 0, imagecolorallocatealpha($target, 0, 0, 0, 127));
                if (! imagecopyresampled($target, $source, (int) floor(($width - $scaledWidth) / 2), 0, 0, 0, $scaledWidth, $height, $sourceWidth, $sourceHeight)) {
                    return null;
                }
                foreach ([70, 55, 40, 25, 10, 0] as $quality) {
                    $candidate = false;
                    ob_start();
                    try {
                        $encoded = imagewebp($target, null, $quality);
                    } finally {
                        $candidate = ob_get_clean();
                    }
                    if ($encoded && is_string($candidate) && $candidate !== '' && strlen($candidate) <= self::MAX_THUMBNAIL_BYTES) {
                        return $candidate;
                    }
                }
            } finally {
                imagedestroy($target);
            }
            $maxHeight = intdiv($maxHeight, 2);
        } while ($maxHeight >= 1);

        return null;
    }

    private function isTrustedUrl(?string $url): bool
    {
        if (MediaAssetUrl::sanitizeCdnUrl($url) === null) {
            return false;
        }
        $parts = parse_url($url);
        $configured = parse_url((string) config('edugames.media.cdn.base_url'));

        return is_array($parts) && is_array($configured)
            && ! isset($parts['user']) && ! isset($parts['pass'])
            && ($parts['port'] ?? 443) === ($configured['port'] ?? 443);
    }
}
