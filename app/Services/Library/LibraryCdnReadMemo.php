<?php

namespace App\Services\Library;

use App\Models\MediaAsset;

final class LibraryCdnReadMemo
{
    /** @var array<int, MediaAsset> */
    private array $assets = [];

    public function has(int $assetId): bool
    {
        return array_key_exists($assetId, $this->assets);
    }

    public function get(int $assetId): MediaAsset
    {
        return $this->assets[$assetId];
    }

    public function put(int $assetId, MediaAsset $asset): void
    {
        $this->assets[$assetId] = $asset;
    }
}
