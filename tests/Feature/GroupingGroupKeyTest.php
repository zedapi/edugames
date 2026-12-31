<?php

use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(EducationSeeder::class);
    Cache::flush();
});

/**
 * @return array<string, mixed>
 */
function keyedGroupingPayload(string $zeroCards, string $oneCards): array
{
    $payload = GameSetFactory::payload(GameContentService::GAME_GROUPING);
    $payload['groups'][0]['key'] = '0';
    $payload['groups'][1]['key'] = '1';

    foreach ($payload['questions'] as $index => $question) {
        $payload['questions'][$index]['group_key'] = $index < 5 ? $zeroCards : $oneCards;
    }

    return $payload;
}

it('grades a card against the exact group key it was saved with', function () {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->post('/uz/games', keyedGroupingPayload('0', '1'))
        ->assertSessionHasNoErrors()
        ->assertRedirect();

    $set = ContentSet::query()->firstOrFail();
    $cards = $set->items()->where('type', GameContentService::ITEM_GROUPING_ELEMENT)->orderBy('sort_order')->get();
    $html = (string) $this->withoutVite()->get('/uz/games/grouping/'.$set->uuid)->assertOk()->getContent();
    expect(preg_match('/data-check-url="([^"]+)"/', $html, $url))->toBe(1);

    foreach ([[0, '0', true], [0, '1', false], [5, '1', true], [5, '0', false]] as [$card, $key, $correct]) {
        $this->postJson(html_entity_decode($url[1]), ['element_id' => $cards[$card]->getKey(), 'group_key' => $key])
            ->assertOk()
            ->assertJsonPath('data.correct', $correct);
    }
});

it('refuses a card key that only loosely matches a group key', function (string $loose) {
    $owner = User::factory()->create();

    $this->actingAs($owner)
        ->post('/uz/games', keyedGroupingPayload('0', $loose))
        ->assertSessionHasErrors(['questions.5.group_key']);

    expect(ContentSet::query()->count())->toBe(0);
})->with(['01', '1.0', '00']);
