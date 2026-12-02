<?php

use App\Models\User;
use App\Services\Games\GameSetQuota;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;

uses(RefreshDatabase::class);

function tombstoneAged(User $user, int $days): void
{
    DB::table('online_quiz_subject_deletions')->insert([
        'user_id' => $user->getKey(),
        'subject_created_at' => now()->subDays($days),
        'created_at' => now()->subDays($days),
    ]);
}

function tombstoneAges(User $user): array
{
    return DB::table('online_quiz_subject_deletions')
        ->where('user_id', $user->getKey())
        ->orderByDesc('subject_created_at')
        ->pluck('subject_created_at')
        ->map(fn (string $at): int => (int) round(now()->diffInDays($at, true)))
        ->all();
}

beforeEach(function (): void {
    $this->freezeTime();
    config()->set('plans.game_set_fair_use', ['limit' => 100, 'window_days' => 30, 'tombstone_retention_days' => 90]);
});

it('removes tombstones older than 90 days, keeps the rest, and leaves the 30-day count untouched', function (): void {
    $user = User::factory()->create();

    foreach ([2, 29, 60, 90, 91, 400] as $days) {
        tombstoneAged($user, $days);
    }

    $quota = app(GameSetQuota::class);
    $countBefore = $quota->fairUseCreatedCount($user);

    $this->artisan('games:prune-quiz-subject-deletions', ['--chunk' => 1])->assertSuccessful();

    expect(tombstoneAges($user))->toBe([2, 29, 60, 90])
        ->and($quota->fairUseCreatedCount($user))->toBe($countBefore)
        ->and($countBefore)->toBe(2);
});

it('never prunes harder than 90 days for an empty, zero or invalid setting', function (mixed $raw): void {
    config()->set('plans.game_set_fair_use.tombstone_retention_days', $raw);
    $user = User::factory()->create();
    tombstoneAged($user, 89);
    tombstoneAged($user, 91);

    $this->artisan('games:prune-quiz-subject-deletions')->assertSuccessful();

    expect(app(GameSetQuota::class)->tombstoneRetentionDays())->toBe(90)
        ->and(tombstoneAges($user))->toBe([89]);
})->with([
    'empty' => [''],
    'zero' => ['0'],
    'negative' => ['-5'],
    'text' => ['soon'],
    'null' => [null],
]);

it('keeps tombstones for at least 30 days and for the whole fair-use window', function (int $configured, int $window, int $expected): void {
    config()->set('plans.game_set_fair_use', ['limit' => 100, 'window_days' => $window, 'tombstone_retention_days' => $configured]);
    $user = User::factory()->create();
    tombstoneAged($user, $expected);
    tombstoneAged($user, $expected + 1);

    $this->artisan('games:prune-quiz-subject-deletions')->assertSuccessful();

    expect(app(GameSetQuota::class)->tombstoneRetentionDays())->toBe($expected)
        ->and(tombstoneAges($user))->toBe([$expected]);
})->with([
    'below the floor' => [10, 30, 30],
    'below a wider window' => [30, 45, 45],
    'above both' => [120, 30, 120],
]);
