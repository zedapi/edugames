<?php

// Loaded from routes/web.php under the web stack: session and CSRF are the entire
// authorization boundary for the token routes below, so these must never move to
// routes/api.php, where neither exists.

use App\Http\Controllers\Chess\ChessApiController;
use App\Http\Controllers\OnlineGameController;
use App\Http\Controllers\OnlineQuizController;
use Illuminate\Support\Facades\Route;

// Guests play both realtime games, so token rotation must work for them too.
// The minted token never exceeds the identity the caller's own session already
// carries, so session + CSRF + throttle is the complete authorization boundary.
Route::post('/api/game-online/token', [OnlineGameController::class, 'token'])
    ->middleware(['throttle:games.online.token'])
    ->name('games.online.token');

Route::post('/api/online-quiz/token', [OnlineQuizController::class, 'token'])
    ->middleware(['throttle:games.online.token'])
    ->name('games.online-quiz.token');

Route::get('/api/online-quiz/subjects', [OnlineQuizController::class, 'subjectsJson'])
    ->middleware(['auth', 'throttle:games.online.token'])
    ->name('games.online-quiz.subjects.json');

Route::get('/api/game-online/translations/{locale}', [OnlineGameController::class, 'translations'])
    ->middleware('throttle:games.online.token')
    ->name('games.online.translations');

// The two internal server-to-server endpoints live in routes/api.php: the Node game
// server authenticates with the shared secret, never with a cookie, and the session
// stack wrote one anonymous `sessions` row per call that nothing ever read.

Route::middleware(['chess.enabled', 'auth'])->prefix('/api/chess')->group(function (): void {
    Route::post('/token', [ChessApiController::class, 'token'])
        ->middleware('throttle:chess.token')
        ->name('api.chess.token');

    Route::post('/bot-games', [ChessApiController::class, 'botGame'])
        ->middleware('throttle:chess.bot-games')
        ->name('api.chess.bot-games');

    Route::post('/lessons/{lesson}', [ChessApiController::class, 'lesson'])
        ->middleware('throttle:chess.lessons')
        ->where('lesson', '[a-z0-9-]+')
        ->name('api.chess.lessons');

    Route::post('/games/{game}/report', [ChessApiController::class, 'report'])
        ->middleware('throttle:chess.report')
        ->whereUuid('game')
        ->name('api.chess.report');

    Route::get('/blocks', [ChessApiController::class, 'blocks'])
        ->middleware('throttle:chess.blocks')
        ->name('api.chess.blocks.index');

    Route::post('/blocks/{publicUserId}', [ChessApiController::class, 'block'])
        ->middleware('throttle:chess.blocks')
        ->where('publicUserId', '[0-9]{1,18}')
        ->name('api.chess.blocks.store');

    Route::delete('/blocks/{publicUserId}', [ChessApiController::class, 'unblock'])
        ->middleware('throttle:chess.blocks')
        ->where('publicUserId', '[0-9]{1,18}')
        ->name('api.chess.blocks.destroy');
});
