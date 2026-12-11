<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

it('reverses and restores the additive search columns on sqlite', function (): void {
    expect(config('database.default'))->toBe('sqlite')
        ->and(config('database.connections.sqlite.database'))->toBe(':memory:');

    $migration = require database_path('migrations/2026_12_11_100000_add_search_blob_and_image_url.php');
    foreach (['search_blob', 'search_title', 'image_url'] as $column) {
        expect(Schema::hasColumn('search_documents', $column))->toBeTrue();
    }
    $migration->down();
    foreach (['search_blob', 'search_title', 'image_url'] as $column) {
        expect(Schema::hasColumn('search_documents', $column))->toBeFalse();
    }
    $migration->up();
    foreach (['search_blob', 'search_title', 'image_url'] as $column) {
        expect(Schema::hasColumn('search_documents', $column))->toBeTrue();
    }
});
