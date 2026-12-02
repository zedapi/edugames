<?php

// Registered under the stateless `api` group from bootstrap/app.php: monitoring
// authenticates with the bearer token, never with a cookie, so no session, locale
// or CSRF may run here. The locale fallback in routes/web.php excludes `internal`.

use App\Http\Controllers\InternalHealthController;
use Illuminate\Support\Facades\Route;

Route::get('/internal/health', InternalHealthController::class)
    ->middleware('throttle:30,1')
    ->name('internal.health');
