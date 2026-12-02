<?php

use App\Support\UploadPolicy;

it('accepts normal and unknown image dimensions', function (): void {
    expect(UploadPolicy::imageDimensionsWithinLimits(1920, 1080))->toBeTrue();
    expect(UploadPolicy::imageDimensionsWithinLimits(0, 0))->toBeTrue();
    expect(UploadPolicy::imageDimensionsWithinLimits(UploadPolicy::MAX_IMAGE_DIMENSION, 1))->toBeTrue();
});

it('rejects decompression-bomb dimensions before any decode', function (): void {
    // Oversized single side.
    expect(UploadPolicy::imageDimensionsWithinLimits(UploadPolicy::MAX_IMAGE_DIMENSION + 1, 10))->toBeFalse();
    // Within per-side bounds but exceeding the total pixel ceiling.
    expect(UploadPolicy::imageDimensionsWithinLimits(11000, 11000))->toBeFalse();
});
