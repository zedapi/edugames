<?php

require_once __DIR__.'/Support.php';

use App\Models\ChessArenaPlayer;
use App\Services\Analytics\DailyAnalyticsService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    chessEnable();
    app()->instance(DailyAnalyticsService::class, Mockery::mock(DailyAnalyticsService::class)->shouldIgnoreMissing());
    chessUser(11, 'malika.sh');
    chessUser(12, 'jasur_07');
});

it('writes final ranks only two minutes after the arena ended', function (): void {
    $arena = chessArena(['starts_at' => now()->subMinutes(70), 'ends_at' => now()->subMinutes(10)]);
    chessStore(['mode' => 'arena', 'arena_id' => $arena->public_id, 'ply_count' => 30, 'ended_at' => now()->subMinutes(15)->getTimestampMs()]);

    $this->travelTo($arena->ends_at->copy()->addMinute());
    $this->artisan('chess:finalize-arenas')->assertSuccessful();
    expect($arena->fresh()->finalized_at)->toBeNull()
        ->and(ChessArenaPlayer::query()->whereNotNull('final_rank')->count())->toBe(0);

    $this->travelTo($arena->ends_at->copy()->addMinutes(3));
    $this->artisan('chess:finalize-arenas')->assertSuccessful();
    expect($arena->fresh()->finalized_at)->not->toBeNull()
        ->and(ChessArenaPlayer::query()->orderBy('user_id')->pluck('final_rank', 'user_id')->all())->toBe([11 => 1, 12 => 2]);
});

it('finalises a cancelled arena two minutes after the cancellation', function (): void {
    $arena = chessArena(['cancelled_at' => now()->subMinutes(5)]);

    $this->artisan('chess:finalize-arenas')->assertSuccessful();

    expect($arena->fresh()->finalized_at)->not->toBeNull();
});

it('does nothing while the flag is off', function (): void {
    config()->set('chess.enabled', false);
    $arena = chessArena(['starts_at' => now()->subHours(3), 'ends_at' => now()->subHours(2)]);

    $this->artisan('chess:finalize-arenas')->assertSuccessful();

    expect($arena->fresh()->finalized_at)->toBeNull();
});
