<?php

use App\Models\GameBuilderDraft;
use App\Models\User;
use App\Services\Games\GameBuilderDraftService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('prunes game builder drafts that have not been updated within the retention window', function () {
    $user = User::factory()->create();
    $drafts = app(GameBuilderDraftService::class);

    $stale = $drafts->save($user, 'tug_of_war', ['form' => ['title' => 'Old draft']], null, PHP_INT_MAX);
    $fresh = $drafts->save($user, 'match_pairs', ['form' => ['title' => 'New draft']], null, PHP_INT_MAX);

    // Age the first draft past the 14-day retention window.
    GameBuilderDraft::whereKey($stale->getKey())->update(['updated_at' => now()->subDays(20)]);

    $this->artisan('games:prune-drafts')->assertSuccessful();

    expect(GameBuilderDraft::whereKey($stale->getKey())->exists())->toBeFalse();
    expect(GameBuilderDraft::whereKey($fresh->getKey())->exists())->toBeTrue();
});
