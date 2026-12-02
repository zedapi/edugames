<?php

use Illuminate\Support\Facades\Route;

it('renders the branded 403 page in the request locale', function (): void {
    Route::middleware('web')->post('/error-probe-403', fn () => abort(403));

    $this->post('/error-probe-403?locale=uz')
        ->assertForbidden()
        ->assertSee(__('errors.forbidden', [], 'uz'));

    $this->post('/error-probe-403?locale=en')
        ->assertForbidden()
        ->assertSee(__('errors.forbidden', [], 'en'));
});

it('renders the branded 429 page when a route is throttled', function (): void {
    Route::middleware(['web', 'throttle:1,1'])->post('/error-probe-429', fn () => response('ok'));

    $this->post('/error-probe-429?locale=uz')->assertOk();

    // The throttle answers before SetLocale runs, so the page must resolve the
    // request locale itself, exactly as the 419 renderer does: explicit query
    // input first, the browser's Accept-Language otherwise.
    $this->post('/error-probe-429', [], ['Accept-Language' => 'uz'])
        ->assertStatus(429)
        ->assertSee(__('errors.too_many_requests', [], 'uz'));

    $this->post('/error-probe-429?locale=en')
        ->assertStatus(429)
        ->assertSee(__('errors.too_many_requests', [], 'en'));
});

it('renders the branded 503 page during maintenance mode without touching the database', function (): void {
    config()->set('app.maintenance.driver', 'cache');
    config()->set('app.maintenance.store', 'array');

    $this->app->maintenanceMode()->activate(['retry' => 60]);

    $queries = 0;
    \Illuminate\Support\Facades\DB::listen(function () use (&$queries): void {
        $queries++;
    });

    try {
        $this->get('/uz')
            ->assertStatus(503)
            ->assertSee(__('errors.maintenance', [], 'uz'));

        // Maintenance aborts before the web stack, so the page must read the
        // locale from the URL path segment on its own.
        $this->get('/en')
            ->assertStatus(503)
            ->assertSee(__('errors.maintenance', [], 'en'));
    } finally {
        $this->app->maintenanceMode()->deactivate();
    }

    expect($queries)->toBe(0);
});
