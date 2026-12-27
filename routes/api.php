<?php

// The stateless group: no session, no CSRF, no cookie authentication. A route that
// needs $request->user() belongs in routes/web.php instead.

use App\Http\Controllers\Auth\UsernameSuggestionController;
use App\Http\Controllers\Chess\ChessInternalController;
use App\Http\Controllers\Live\LiveInternalController;
use App\Http\Controllers\OnlineGameController;
use Illuminate\Support\Facades\Route;

Route::get('/v1/auth/username-suggestion', UsernameSuggestionController::class)
    ->middleware('throttle:auth.username-suggest')
    ->name('api.auth.username-suggestion');

// api.search lives in routes/web.php: the header dropdown must see the signed-in user,
// and Laravel's `api` group starts no session, so $request->user() would always be null.

// Server-to-server: the Node game server authenticates with the shared internal secret
// (plus the optional IP allowlist), never with a cookie, so the stateless group is the
// correct stack — the session one wrote an anonymous row per call that nothing read.
Route::get('/game-online/catalog', [OnlineGameController::class, 'catalog'])
    ->middleware('throttle:games.online.internal')
    ->name('games.online.internal.catalog');

Route::get('/game-online/content-sets/{contentSetId}', [OnlineGameController::class, 'contentSet'])
    ->middleware('throttle:games.online.internal')
    ->whereNumber('contentSetId')
    ->name('games.online.internal.content-set');

Route::post('/game-online/reports', [OnlineGameController::class, 'report'])
    ->middleware('throttle:games.online.internal')
    ->name('games.online.internal.reports');

Route::middleware(['chess.enabled', 'throttle:games.online.internal'])->prefix('/chess/internal')->group(function (): void {
    Route::get('/arenas', [ChessInternalController::class, 'arenas'])->name('chess.internal.arenas');

    Route::get('/arenas/{arena}/standings', [ChessInternalController::class, 'standings'])
        ->whereUuid('arena')
        ->name('chess.internal.standings');

    Route::post('/results', [ChessInternalController::class, 'store'])->name('chess.internal.results');
});

Route::middleware('throttle:live.internal')->prefix('/live/internal')->group(function (): void {
    Route::get('/desired', [LiveInternalController::class, 'desired'])->name('live.internal.desired');

    Route::post('/sessions/{session}/output', [LiveInternalController::class, 'output'])
        ->where('session', '[0-9]{1,18}')
        ->name('live.internal.output');

    Route::post('/report', [LiveInternalController::class, 'report'])->name('live.internal.report');
});
