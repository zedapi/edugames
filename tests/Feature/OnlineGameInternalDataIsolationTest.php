<?php

use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

const INTERNAL_SECRET = 'internal-secret-iso-999';

beforeEach(function (): void {
    Cache::flush();
    config()->set('edugames.game_online.internal_secret', INTERNAL_SECRET);
    config()->set('edugames.game_online.token_secret', 'token-secret-iso');
    config()->set('edugames.game_online.internal_allowlist', '');
});

/**
 * A published tug-of-war set with two answerable questions — the minimum the
 * online-game catalog and question bundle require before they will expose it.
 */
function publishedOnlineSet(User $owner, string $title = 'Owner set'): ContentSet
{
    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => $title,
        'type' => GameContentService::SET_TYPE,
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'status' => 'published',
        'language' => 'uz',
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);

    foreach ([['2 + 2?', ['3', '4'], 1], ['Yer shakli?', ['Yassi', 'Shar'], 1]] as $order => [$prompt, $options, $correctIndex]) {
        $item = ContentItem::query()->create([
            'set_id' => $set->getKey(),
            'type' => GameContentService::ITEM_TEST,
            'prompt' => $prompt,
            'sort_order' => $order,
        ]);

        foreach ($options as $optionIndex => $text) {
            ContentItemOption::query()->create([
                'item_id' => $item->getKey(),
                'text' => $text,
                'is_correct' => $optionIndex === $correctIndex,
                'sort_order' => $optionIndex,
            ]);
        }
    }

    return $set;
}

it('exposes only the requested user own sets in the internal catalog', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $set = publishedOnlineSet($owner, 'Private owner catalog set');

    // Positive control: the owner sees their own set.
    $this->withHeaders(['X-Game-Online-Secret' => INTERNAL_SECRET])
        ->getJson('/api/game-online/catalog?user_id='.$owner->getKey())
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('subjects.0.id', (int) $set->getKey());

    // Isolation: a different user's catalog must not contain the owner's set,
    // even though the caller holds a valid internal secret.
    $this->withHeaders(['X-Game-Online-Secret' => INTERNAL_SECRET])
        ->getJson('/api/game-online/catalog?user_id='.$stranger->getKey())
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonPath('subjects', []);
});

it('refuses an internal question bundle for a set owned by another user', function (): void {
    $owner = User::factory()->create();
    $stranger = User::factory()->create();
    $set = publishedOnlineSet($owner);

    // Positive control: the owning user resolves the full bundle.
    $this->withHeaders(['X-Game-Online-Secret' => INTERNAL_SECRET])
        ->getJson('/api/game-online/content-sets/'.$set->getKey().'?user_id='.$owner->getKey())
        ->assertOk()
        ->assertJsonPath('ok', true)
        ->assertJsonCount(2, 'questions');

    // Isolation: the same set requested on behalf of another user is denied at
    // the data layer (ownership scoped query), returning 422 and no questions.
    $this->withHeaders(['X-Game-Online-Secret' => INTERNAL_SECRET])
        ->getJson('/api/game-online/content-sets/'.$set->getKey().'?user_id='.$stranger->getKey())
        ->assertStatus(422)
        ->assertJsonPath('ok', false);
});

it('rejects an internal content-set request that names no valid user', function (): void {
    $owner = User::factory()->create();
    $set = publishedOnlineSet($owner);

    $this->withHeaders(['X-Game-Online-Secret' => INTERNAL_SECRET])
        ->getJson('/api/game-online/content-sets/'.$set->getKey())
        ->assertStatus(404)
        ->assertJsonPath('ok', false);
});

it('does not expose a draft set through the internal question bundle', function (): void {
    $owner = User::factory()->create();
    $set = publishedOnlineSet($owner);
    $set->forceFill(['status' => 'draft'])->save();

    $this->withHeaders(['X-Game-Online-Secret' => INTERNAL_SECRET])
        ->getJson('/api/game-online/content-sets/'.$set->getKey().'?user_id='.$owner->getKey())
        ->assertStatus(422)
        ->assertJsonPath('ok', false);
});
