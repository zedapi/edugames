<?php

use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
    Cache::flush();
});

// O-370 split the one number that meant the opening count, the removal floor and
// the save floor. The save floor is the half the server owns.
it('still refuses a set saved with fewer than five questions', function (): void {
    $owner = User::factory()->create();
    app(\App\Services\Billing\FreeSubscriptionService::class)->ensure($owner);
    $owner->unsetRelation('activeSubscription');
    $owner->activeSubscription()->update(['legacy_unlimited_game_sets' => true]);
    $owner->unsetRelation('activeSubscription');

    $payload = GameSetFactory::payload(GameContentService::GAME_TUG_OF_WAR);
    $payload['questions'] = array_slice($payload['questions'], 0, 4);

    $this->actingAs($owner)
        ->post('/uz/games', $payload)
        ->assertSessionHasErrors(['questions']);
});

it('opens the builder with one slot and keeps the delete control down to one row', function (): void {
    $markup = (string) file_get_contents(resource_path('views/pages/games/partials/content-set-form.blade.php'));
    $script = (string) file_get_contents(resource_path('js/app.js'));

    expect($markup)->toContain('questions.length <= removeFloor')
        ->and($markup)->not->toContain('questions.length <= min')
        ->and($script)->toContain('openSlots: 1,')
        ->and($script)->toContain('removeFloor: 1,')
        ->and($script)->toContain('while (this.questions.length < this.openSlots)')
        ->and($script)->toContain('if (this.questions.length <= this.removeFloor)');
});

it('states the save floor as progress on the builder page', function (): void {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->get('/uz/games/create?game=tug-of-war')
        ->assertOk()
        // The line is bound through x-text, so the dictionary string reaches the
        // page JSON-escaped; the stem is what proves it rendered.
        ->assertSee('Kiritildi: :count', false)
        ->assertSee('effectiveQuestions().length', false);
});
