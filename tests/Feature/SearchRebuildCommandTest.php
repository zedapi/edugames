<?php

use App\Models\SearchDocument;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('rebuilds the denormalized static search documents and reports the processed count', function (): void {
    // Static game documents are produced only by the rebuild, not by the
    // migration-seeded education-subject/plan documents.
    expect(SearchDocument::query()->where('searchable_type', 'static_game')->exists())->toBeFalse();

    $initialTotal = SearchDocument::query()->count();

    $this->artisan('search:rebuild')
        ->expectsOutputToContain('Search index rebuilt.')
        ->assertSuccessful();

    expect(SearchDocument::query()->where('searchable_type', 'static_game')->count())->toBeGreaterThan(0)
        ->and(SearchDocument::query()->where('document_key', 'static_game:uz:tug_of_war')->exists())->toBeTrue()
        ->and(SearchDocument::query()->count())->toBeGreaterThan($initialTotal);
});

it('is idempotent and never duplicates search documents across repeated rebuilds', function (): void {
    $this->artisan('search:rebuild')->assertSuccessful();

    $firstTotal = SearchDocument::query()->count();
    expect($firstTotal)->toBeGreaterThan(0);

    $this->artisan('search:rebuild')->assertSuccessful();

    $secondTotal = SearchDocument::query()->count();
    $distinctKeys = SearchDocument::query()->distinct()->count('document_key');

    expect($secondTotal)->toBe($firstTotal)
        ->and($distinctKeys)->toBe($secondTotal);
});

it('clamps an out-of-range chunk option and still rebuilds', function (): void {
    $this->artisan('search:rebuild', ['--chunk' => 1])->assertSuccessful();
    expect(SearchDocument::query()->count())->toBeGreaterThan(0);

    $this->artisan('search:rebuild', ['--chunk' => 999999])->assertSuccessful();
    expect(SearchDocument::query()->count())->toBeGreaterThan(0);
});
