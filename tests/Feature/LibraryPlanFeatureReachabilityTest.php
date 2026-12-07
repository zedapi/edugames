<?php

use App\Filament\Resources\Plans\PlanResource;
use App\Models\Plan;
use App\Services\Library\LibraryAccessService;
use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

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

it('grants library reading on the paid plans and leaves free and gift without it', function (): void {
    $this->seed(PlansSeeder::class);

    foreach (['plus', 'premium', 'vip', 'team'] as $code) {
        $plan = Plan::query()->where('code', $code)->firstOrFail();

        expect($plan->features()->where('feature_key', 'library')->where('unlimited', true)->exists())->toBeTrue();
    }

    foreach (['free', 'gift'] as $code) {
        $plan = Plan::query()->where('code', $code)->firstOrFail();

        expect($plan->features()->where('feature_key', 'library')->exists())->toBeFalse();
    }
});

it('treats the library entitlement as access rather than a quota', function (): void {
    expect(config('plans.access_features'))->toContain(LibraryAccessService::FEATURE_KEY)
        ->and(config('plans.feature_order'))->toHaveKey(LibraryAccessService::FEATURE_KEY);
});

it('drops a library grant that was inserted by hand', function (): void {
    $this->seed(PlansSeeder::class);

    $gift = Plan::query()->where('code', 'gift')->firstOrFail();
    $gift->features()->create([
        'feature_key' => 'library',
        'unlimited' => true,
        'limit_value' => null,
        'period' => 'lifetime',
    ]);

    $this->seed(PlansSeeder::class);

    expect($gift->features()->where('feature_key', 'library')->exists())->toBeFalse();

    foreach (['plus', 'premium', 'vip', 'team'] as $code) {
        $plan = Plan::query()->where('code', $code)->firstOrFail();

        expect($plan->features()->where('feature_key', 'library')->where('unlimited', true)->exists())->toBeTrue();
    }
});
