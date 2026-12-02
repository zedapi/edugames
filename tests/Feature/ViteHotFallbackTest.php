<?php

use Database\Seeders\PlansSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Foundation\Testing\RefreshDatabaseState;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->seed(PlansSeeder::class);
});

it('falls back to built vite assets when the hot file points to an unreachable dev server', function () {
    $hotFile = public_path('hot');
    $originalContents = is_file($hotFile) ? file_get_contents($hotFile) : null;

    file_put_contents($hotFile, 'http://127.0.0.1:65123');

    $this->refreshApplication();

    // refreshApplication() opens a fresh :memory: connection; re-bind the migrated
    // and seeded PDO so the rebooted app still sees the home page's plans.
    $connection = (string) app('config')->get('database.default');
    if (isset(RefreshDatabaseState::$inMemoryConnections[$connection])) {
        app('db')->connection($connection)->setPdo(
            RefreshDatabaseState::$inMemoryConnections[$connection]
        );
    }

    try {
        $this->get('/uz')
            ->assertOk()
            ->assertDontSee('http://127.0.0.1:65123/@vite/client', false)
            ->assertDontSee('http://127.0.0.1:65123/resources/js/app.js', false)
            ->assertSee('/build/assets/', false);
    } finally {
        if ($originalContents === false || $originalContents === null) {
            @unlink($hotFile);
        } else {
            file_put_contents($hotFile, $originalContents);
        }

        $this->refreshApplication();
    }
});
