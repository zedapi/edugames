<?php

// Loaded from routes/web.php under the web stack: session and CSRF are the entire
// authorization boundary for the token routes below, so these must never move to
// routes/api.php, where neither exists.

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
