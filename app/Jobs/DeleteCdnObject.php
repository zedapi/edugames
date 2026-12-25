<?php

namespace App\Jobs;

use App\Models\MediaAsset;
use App\Services\Media\CdnMediaClient;
use App\Services\Media\CdnTimeBudget;
use App\Support\MediaAssetReferences;
use App\Support\MediaAssetUrl;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class DeleteCdnObject implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    private const CDN_SECONDS = 60;

    public int $tries = 8;

    public int $timeout = 75;

    public function __construct(
        public readonly string $cdnUuid,
        public readonly int $userId,
        public readonly bool $keepBlocked = true,
    ) {}

    /**
     * @return list<int>
     */
    public function backoff(): array
    {
        return [60, 300, 900, 3600, 10800, 21600, 43200];
    }

    public function handle(CdnMediaClient $cdn): void
    {
        $held = $this->heldBy();

        if ($held !== null) {
            Log::warning('cdn media delete stopped', [
                'cdn_uuid' => $this->cdnUuid,
                'media_id' => $held[0],
                'reason' => $held[1],
            ]);

            return;
        }

        if (! $cdn->enabled()) {
            throw new RuntimeException('cdn_media_not_configured');
        }

        app(CdnTimeBudget::class)->within(self::CDN_SECONDS, fn () => $cdn->deleteByUuid($this->cdnUuid, $this->userId));
    }

    /**
     * @return array{int, string}|null
     */
    private function heldBy(): ?array
    {
        $rows = MediaAsset::withTrashed()
            ->where('path', 'cdn/'.$this->cdnUuid)
            ->orWhere('metadata->cdn->uuid', $this->cdnUuid)
            ->get();

        foreach ($rows as $row) {
            $id = (int) $row->getKey();

            if ($this->keepBlocked && MediaAssetUrl::cdnTerminalUnusable((array) data_get($row->metadata, 'cdn')) === 'blocked') {
                return [$id, 'blocked'];
            }

            if (MediaAssetReferences::isReferenced($id) || MediaAssetReferences::otherReferencedIds([$id]) !== []) {
                return [$id, 'referenced'];
            }
        }

        return null;
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('cdn media delete gave up', [
            'cdn_uuid' => $this->cdnUuid,
            'user_id' => $this->userId,
            'exception' => $exception === null ? null : $exception::class,
        ]);
    }
}
