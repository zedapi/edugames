<?php

use App\Filament\Resources\Plans\PlanResource;
use App\Services\Library\LibraryAccessService;

it('offers the library entitlement in the plan editor', function (): void {
    expect(config('plans.feature_keys'))->toContain(LibraryAccessService::FEATURE_KEY)
        ->and(array_keys(PlanResource::featureOptions()))->toContain(LibraryAccessService::FEATURE_KEY);
});

it('names the library entitlement in every supported locale', function (): void {
    foreach (['en', 'uz', 'ru', 'de', 'es'] as $locale) {
        $name = __('pricing.feature_names.'.LibraryAccessService::FEATURE_KEY, [], $locale);
        $description = __('pricing.features.'.LibraryAccessService::FEATURE_KEY, [], $locale);

        expect($name)->not->toStartWith('pricing.')
            ->and($description)->not->toStartWith('pricing.');
    }
});

it('treats the library entitlement as access rather than a quota', function (): void {
    expect(config('plans.access_features'))->toContain(LibraryAccessService::FEATURE_KEY)
        ->and(config('plans.feature_order'))->toHaveKey(LibraryAccessService::FEATURE_KEY);
});
