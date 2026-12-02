<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Schema;

uses(RefreshDatabase::class);

it('refuses to roll back the schema baseline in any environment', function (): void {
    $migration = require database_path('migrations/2026_06_20_230000_load_schema_baseline.php');

    // Fail-closed BEFORE any schema mutation: the exception must fire in a
    // non-production environment and no table may be dropped.
    expect(fn () => $migration->down())->toThrow(RuntimeException::class);
    expect(Schema::hasTable('users'))->toBeTrue();
});
