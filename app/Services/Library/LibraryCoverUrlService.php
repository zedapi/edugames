<?php

namespace App\Services\Library;

use App\Models\LibraryBook;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Media\CdnMediaClient;
use App\Support\MediaAssetUrl;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

class LibraryCoverUrlService
{
    /**
     * How long a failed mint is remembered. A catalogue page renders twelve covers and the
     * detail page four more, each its own API call with a 60 s timeout and a retry ladder,
     * so an unavailable CDN would otherwise be paid for once per card on every request.
     */
    private const FAILURE_CACHE_SECONDS = 30;

    /**
     * The window every cover shares. The CDN computes the `exp` boundary from this number,
     * so two covers minted with different values never land in the same window and each one
     * costs its own API call.
     */
    public const CACHE_SECONDS = 300;

    /**
     * Twice the window, and the factor is load-bearing. `exp` is snapped **down** to the
     * boundary, so asking for exactly one window can return a URL with almost no life left;
     * asking for two guarantees at least one window of remaining life whenever in the window
     * the mint happens.
     */
    private const TTL_SECONDS = self::CACHE_SECONDS * 2;

    public function __construct(private readonly CdnMediaClient $cdn) {}

    public function forBook(?LibraryBook $book): ?string
    {
        return $this->forAsset($book?->coverMedia);
    }

    /**
     * Library covers upload private, and a private asset carries no `preview_url` and no
     * `variants` — the fields every other module reads. A signed URL is the only way to
     * render one, and it is minted as the asset's owner because the CDN does not require
     * the viewer to be the owner and the catalogue is open to guests.
     */
    public function forAsset(?MediaAsset $asset): ?string
    {
        if (! $asset instanceof MediaAsset || ! MediaAssetUrl::cdnAssetIsServable($asset)) {
            return null;
        }

        $failureKey = 'library:cover:unavailable:'.$asset->getKey();

        if (Cache::get($failureKey) !== null) {
            return null;
        }

        $owner = new User;
        $owner->forceFill(['id' => (int) $asset->user_id]);

        // A cover the CDN cannot mint right now is a missing image, which every call site
        // already guards for. Letting the exception out instead turns one unreachable
        // asset into a 500 on the whole catalogue, the book page and the admin list.
        try {
            return $this->cdn->signedUrl($asset, $owner, self::TTL_SECONDS, self::CACHE_SECONDS);
        } catch (Throwable $exception) {
            Cache::put($failureKey, true, self::FAILURE_CACHE_SECONDS);

            Log::warning('library.cover.mint_failed', [
                'media_asset_id' => (int) $asset->getKey(),
                'exception' => $exception::class,
            ]);

            return null;
        }
    }
}
