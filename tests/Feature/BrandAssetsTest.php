<?php

use App\Support\BrandAssets;

it('returns the configured CDN brand logo urls by default', function () {
    expect(BrandAssets::logoWhiteUrl())->toBe(config('edugames.branding.logo_white_url'));
    expect(BrandAssets::logoBlackUrl())->toBe(config('edugames.branding.logo_black_url'));
    expect(BrandAssets::logoWhiteUrl())->toStartWith('https://cdn.edugames.uz/');
});

it('falls back to the static logo path when the branding url is empty', function () {
    config([
        'edugames.branding.logo_white_url' => '',
        'edugames.branding.logo_black_url' => null,
    ]);

    expect(BrandAssets::logoWhiteUrl())->toContain('/images/logo/logo-w.png');
    expect(BrandAssets::logoBlackUrl())->toContain('/images/logo/logo-b.png');
});

it('points the fallback at files that are actually shipped and at no php route', function () {
    foreach (['logo-w.png', 'logo-b.png'] as $logo) {
        expect(is_file(public_path('images/logo/'.$logo)))->toBeTrue();

        $this->get('/images/logo/'.$logo)->assertNotFound();
    }
});
