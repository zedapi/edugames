<?php

it('prevents the schema baseline from being rolled back in production', function (): void {
    $originalEnvironment = app()->environment();
    app()->instance('env', 'production');

    try {
        $migration = require database_path('migrations/2026_06_20_230000_load_schema_baseline.php');

        expect(fn () => $migration->down())
            ->toThrow(RuntimeException::class, 'The schema baseline is forward-only and can never be rolled back.');
    } finally {
        app()->instance('env', $originalEnvironment);
    }
});
