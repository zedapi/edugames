<?php

use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

const REQUIRED_DESCRIPTION_BUILDERS = [
    GameContentService::GAME_TUG_OF_WAR,
    GameContentService::GAME_GROUPING,
    GameContentService::GAME_MATCH_PAIRS,
    GameContentService::GAME_JEOPARDY,
    GameContentService::GAME_TICKETS,
];

function requiredDescriptionOwner(): User
{
    $owner = User::factory()->create();
    app(\App\Services\Billing\FreeSubscriptionService::class)->ensure($owner);
    $owner->unsetRelation('activeSubscription');
    $owner->activeSubscription()->update(['legacy_unlimited_game_sets' => true]);
    $owner->unsetRelation('activeSubscription');

    return $owner;
}

// O-375 made the description a server-side requirement in every question-set
// game, so each builder marks it required the way it marks the title.
it('marks the description required in every question-set builder', function (string $gameKey): void {
    $html = (string) $this->actingAs(requiredDescriptionOwner())
        ->get('/uz/games/create?game='.$gameKey)
        ->assertOk()
        ->getContent();

    $label = (string) preg_replace('/\s+/', ' ', $html);

    expect($label)->toContain(__('games.fields.description', [], 'uz').'<span class="text-error-500">*</span>');

    expect(preg_match('/<textarea[^>]*name="description"[^>]*>/', $html, $matches))->toBe(1);
    expect($matches[0])->toContain('required');
})->with(REQUIRED_DESCRIPTION_BUILDERS);

// The Edu Quiz subject route allows a set with no description (SR-02), so its
// field must not pick the marker up from the shared partials.
it('leaves the quiz subject description optional', function (): void {
    $html = (string) $this->actingAs(requiredDescriptionOwner())
        ->get('/uz/games/online-quiz/create')
        ->assertOk()
        ->getContent();

    expect(preg_match('/<textarea[^>]*name="description"[^>]*>/', $html, $matches))->toBe(1);
    expect($matches[0])->not->toContain('required');
});
