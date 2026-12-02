<?php

use App\Support\UploadPolicy;

/**
 * The CDN refuses above 8000 px on a side and 64 MP. A local guard that is looser
 * than the remote one turns a rejectable upload into an opaque failure at the CDN.
 */
it('keeps the local decode guard nested under the cdn ceiling', function (): void {
    expect(UploadPolicy::MAX_IMAGE_DIMENSION)->toBeLessThanOrEqual(8000);
    expect(UploadPolicy::MAX_IMAGE_PIXELS)->toBeLessThanOrEqual(64_000_000);
});

it('refuses a side the cdn would refuse', function (): void {
    expect(UploadPolicy::imageDimensionsWithinLimits(8001, 10))->toBeFalse();
    expect(UploadPolicy::imageDimensionsWithinLimits(10, 8001))->toBeFalse();
    expect(UploadPolicy::imageDimensionsWithinLimits(8000, 1000))->toBeTrue();
});
