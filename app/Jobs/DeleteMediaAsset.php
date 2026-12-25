<?php

namespace App\Jobs;

use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\LibraryBook;
use App\Models\MediaAsset;
use App\Models\Profile;
use App\Services\Media\CdnTimeBudget;
use App\Services\Media\MediaUploadService;
use App\Support\BlogSupport;
use App\Support\LibrarySupport;
use App\Support\MediaAssetUrl;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;
use Illuminate\Support\Facades\Log;

class DeleteMediaAsset implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    private const CDN_SECONDS = 60;

    // Bound the CDN/storage delete so a hung remote call cannot outlive the
    // queue retry_after window and get re-reserved.
    public int $timeout = 75;

    public function __construct(
        public readonly int $mediaAssetId,
    ) {}

    public function handle(MediaUploadService $mediaUploads): void
    {
        $asset = MediaAsset::withTrashed()->find($this->mediaAssetId);
        if (! $asset) {
            return;
        }

        if (Profile::withTrashed()->where('avatar_media_id', $asset->getKey())->exists()) {
            return;
        }

        // Without these the sweep nulls a live book's handle: a silent unpublish with no
        // error anywhere, because the foreign key has to be nullOnDelete.
        if (LibrarySupport::isReady()) {
            if (LibraryBook::withTrashed()->where('pdf_media_id', $asset->getKey())->exists()) {
                return;
            }

            if (LibraryBook::withTrashed()->where('cover_media_id', $asset->getKey())->exists()) {
                return;
            }
        }

        if (BlogSupport::isReady()) {
            if (BlogCategory::withTrashed()->where('image_media_id', $asset->getKey())->exists()) {
                return;
            }

            if (BlogPost::withTrashed()->where('cover_image_media_id', $asset->getKey())->exists()) {
                return;
            }
        }

        // A moderation block is kept whole — row and object — exactly as the purge sweep keeps it,
        // so an operator can lift a false positive; deleting one of the two would either orphan the
        // object or discard the upload O-265 asks to keep
        if (MediaAssetUrl::cdnTerminalUnusable((array) data_get($asset->metadata, 'cdn')) === 'blocked') {
            Log::info('media.delete.skipped_blocked', ['media_asset_id' => $asset->getKey()]);

            return;
        }

        app(CdnTimeBudget::class)->within(self::CDN_SECONDS, fn () => $mediaUploads->deleteAssetFile($asset));

        $asset->forceDelete();
    }
}
