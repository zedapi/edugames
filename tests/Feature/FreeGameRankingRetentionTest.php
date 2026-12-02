<?php

use App\Models\FreeGameRanking;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

function stalenessRanking(array $attributes, string $updatedAt): FreeGameRanking
{
    $ranking = FreeGameRanking::query()->create(array_merge([
        'game_slug' => 'colors',
        'username' => 'Player',
        'level' => 1,
        'score' => 10,
        'duration_seconds' => 30,
    ], $attributes));

    // `updated_at` is what the window measures, and creating the row stamps it as now.
    FreeGameRanking::query()->whereKey($ranking->getKey())->update(['updated_at' => $updatedAt]);

    return $ranking->refresh();
}

it('reports the stale guest rows without deleting anything by default', function (): void {
    config()->set('games.free_game_rankings.guest_retention_days', 365);

    stalenessRanking(['identity_key' => 'g:stale'], now()->subDays(400)->toDateTimeString());

    $this->artisan('free-games:prune-rankings')->assertSuccessful();

    expect(FreeGameRanking::query()->count())->toBe(1);
});

it('removes guest rows past the retention window and keeps everything else', function (): void {
    config()->set('games.free_game_rankings.guest_retention_days', 365);

    $user = User::factory()->create();

    stalenessRanking(['identity_key' => 'g:stale'], now()->subDays(400)->toDateTimeString());
    stalenessRanking(['identity_key' => 'g:fresh'], now()->subDays(10)->toDateTimeString());
    stalenessRanking(
        ['identity_key' => 'u:'.$user->getKey(), 'user_id' => $user->getKey()],
        now()->subDays(400)->toDateTimeString(),
    );

    $this->artisan('free-games:prune-rankings --apply')->assertSuccessful();

    $remaining = FreeGameRanking::query()->pluck('identity_key')->all();

    expect($remaining)->toHaveCount(2)
        ->and($remaining)->toContain('g:fresh')
        ->and($remaining)->toContain('u:'.$user->getKey())
        ->and($remaining)->not->toContain('g:stale');
});

it('keeps a guest row whose last improvement is inside the window', function (): void {
    config()->set('games.free_game_rankings.guest_retention_days', 30);

    stalenessRanking(['identity_key' => 'g:recent'], now()->subDays(29)->toDateTimeString());

    $this->artisan('free-games:prune-rankings --apply')->assertSuccessful();

    expect(FreeGameRanking::query()->count())->toBe(1);
});

it('treats a non-positive retention window as one day rather than as no retention', function (): void {
    config()->set('games.free_game_rankings.guest_retention_days', 0);

    stalenessRanking(['identity_key' => 'g:yesterday'], now()->subDays(2)->toDateTimeString());
    stalenessRanking(['identity_key' => 'g:now'], now()->toDateTimeString());

    $this->artisan('free-games:prune-rankings --apply')->assertSuccessful();

    expect(FreeGameRanking::query()->pluck('identity_key')->all())->toBe(['g:now']);
});
