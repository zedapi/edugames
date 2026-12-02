<?php

use App\Models\MediaAsset;
use App\Support\MediaAssetUrl;

function failClosedAsset(array $cdn): MediaAsset
{
    $asset = new MediaAsset;
    $asset->forceFill([
        'disk' => 'cdn',
        'metadata' => ['cdn' => $cdn],
    ]);

    return $asset;
}

beforeEach(function (): void {
    config(['edugames.media.cdn.base_url' => 'https://cdn.edugames.uz']);
});

it('emits a url only for a ready asset', function (): void {
    $ready = failClosedAsset([
        'uuid' => '0f8fad5b-d9cb-469f-a165-70867728950e',
        'status' => 'ready',
        'scan_status' => 'clean',
        'preview_url' => 'https://cdn.edugames.uz/f/0f8fad5b.webp',
        'variants' => ['thumb' => 'https://cdn.edugames.uz/f/0f8fad5b_thumb.webp'],
    ]);

    expect(MediaAssetUrl::cdnPreviewUrl($ready))->toBe('https://cdn.edugames.uz/f/0f8fad5b.webp');
    expect(MediaAssetUrl::cdnVariantUrl($ready, 'thumb'))
        ->toBe('https://cdn.edugames.uz/f/0f8fad5b_thumb.webp');
});

it('withholds the url for any state that is not ready', function (mixed $status): void {
    $asset = failClosedAsset([
        'status' => $status,
        'scan_status' => 'clean',
        'preview_url' => 'https://cdn.edugames.uz/f/0f8fad5b.webp',
        'variants' => ['thumb' => 'https://cdn.edugames.uz/f/0f8fad5b_thumb.webp'],
    ]);

    expect(MediaAssetUrl::cdnPreviewUrl($asset))->toBeNull();
    expect(MediaAssetUrl::cdnVariantUrl($asset, 'thumb'))->toBeNull();
})->with(['failed', 'processing', 'quarantined', 'disabled', '', null, 0]);

it('treats a non-scalar status as unusable', function (): void {
    expect(MediaAssetUrl::cdnStateIsServable(['ready'], 'clean'))->toBeFalse();
});

it('withholds the url when the scanner blocked or errored on the asset', function (string $scanStatus): void {
    $asset = failClosedAsset([
        'status' => 'ready',
        'scan_status' => $scanStatus,
        'preview_url' => 'https://cdn.edugames.uz/f/0f8fad5b.webp',
    ]);

    expect(MediaAssetUrl::cdnPreviewUrl($asset))->toBeNull();
})->with(['infected', 'malicious', 'quarantined', 'failed', 'error']);

/**
 * `skipped` is the CDN's null scanner and the contract calls it evidence that nothing was
 * scanned, not a pass; `pending` is a scan that has not finished. Neither is on the blocked
 * list, so a blocklist reading served both — and this gate is what decides whether a signed
 * credential is minted for a library PDF.
 */
it('withholds the url unless the scan positively passed', function (mixed $scanStatus): void {
    $asset = failClosedAsset([
        'status' => 'ready',
        'scan_status' => $scanStatus,
        'preview_url' => 'https://cdn.edugames.uz/f/0f8fad5b.webp',
        'variants' => ['thumb' => 'https://cdn.edugames.uz/f/0f8fad5b_thumb.webp'],
    ]);

    expect(MediaAssetUrl::cdnPreviewUrl($asset))->toBeNull()
        ->and(MediaAssetUrl::cdnVariantUrl($asset, 'thumb'))->toBeNull()
        ->and(MediaAssetUrl::cdnAssetIsServable($asset))->toBeFalse();
})->with(['skipped', 'pending', 'unknown-future-value', '', null]);

it('treats a non-scalar scan status as unusable', function (): void {
    expect(MediaAssetUrl::cdnStateIsServable('ready', ['clean']))->toBeFalse();
});

it('serves a ready asset for every scan outcome that means it passed', function (string $scanStatus): void {
    $asset = failClosedAsset([
        'status' => 'ready',
        'scan_status' => $scanStatus,
        'preview_url' => 'https://cdn.edugames.uz/f/0f8fad5b.webp',
    ]);

    expect(MediaAssetUrl::cdnPreviewUrl($asset))->toBe('https://cdn.edugames.uz/f/0f8fad5b.webp');
})->with(MediaAssetUrl::CLEAN_SCAN_STATUSES);

it('rejects a cdn url whose path is not a contract delivery shape', function (?string $url): void {
    expect(MediaAssetUrl::sanitizeCdnUrl($url))->toBeNull();
})->with([
    'https://cdn.edugames.uz/library/books/abc/pdfs/textbook.pdf',
    'https://cdn.edugames.uz/uploads/f/0f8fad5b.webp',
    'https://cdn.edugames.uz/',
    'https://cdn.edugames.uz.evil.test/f/0f8fad5b.webp',
    'http://cdn.edugames.uz/f/0f8fad5b.webp',
]);

it('accepts the two documented delivery shapes', function (string $url): void {
    expect(MediaAssetUrl::sanitizeCdnUrl($url))->toBe($url);
})->with([
    'https://cdn.edugames.uz/f/0f8fad5b-d9cb-469f-a165-70867728950e.webp',
    'https://cdn.edugames.uz/s/0f8fad5b-d9cb-469f-a165-70867728950e?exp=1&sig=x',
]);
