<?php

use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

/**
 * CR-03: `content_sets.language` is nullable, and the two internal-API paths that
 * publish it ran through `app()->getLocale()` when it was absent. `routes/api.php`
 * is the stateless `api` group, so that locale is never the caller's — it is the
 * app default. A NULL-language set was therefore advertised to the lobby as an
 * Uzbek room, and every player filtering by their own language stopped seeing it.
 *
 * Both writers are asserted together: the catalog entry the create modal reads
 * and the bundle `subject.language` that becomes `room.language`, which is the
 * field `lobby-directory.cjs` filters on.
 */
uses(RefreshDatabase::class);

const CATALOG_LANGUAGE_SECRET = 'internal-secret-catalog-language-19';

beforeEach(function (): void {
    Cache::flush();
    config()->set('edugames.game_online.internal_secret', CATALOG_LANGUAGE_SECRET);
    config()->set('edugames.game_online.internal_allowlist', '');

    // The app locale is pinned away from the empty string on purpose: the absent
    // value has to resolve to '' and not to whatever locale happens to be booted,
    // so a fixture sharing the two would hide the seam.
    config()->set('app.locale', 'de');
    app()->setLocale('de');
});

function catalogLanguageSet(User $owner, ?string $language): ContentSet
{
    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => 'Catalog language set',
        'type' => GameContentService::SET_TYPE,
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'language' => $language,
        'config' => [
            'game_key' => GameContentService::GAME_TUG_OF_WAR,
            'supported_games' => [GameContentService::GAME_TUG_OF_WAR],
        ],
    ]);

    foreach (range(1, 2) as $index) {
        $item = ContentItem::query()->create([
            'set_id' => $set->getKey(),
            'type' => GameContentService::ITEM_TEST,
            'prompt' => 'Savol '.$index,
            'language' => 'uz',
            'sort_order' => $index - 1,
        ]);

        foreach (['Javob A '.$index, 'Javob B '.$index] as $optionIndex => $text) {
            ContentItemOption::query()->create([
                'item_id' => $item->getKey(),
                'text' => $text,
                'is_correct' => $optionIndex === 1,
                'sort_order' => $optionIndex,
            ]);
        }
    }

    return $set->fresh();
}

function catalogLanguageGet(string $url): Illuminate\Testing\TestResponse
{
    return test()
        ->withHeaders(['X-Game-Online-Secret' => CATALOG_LANGUAGE_SECRET])
        ->getJson($url);
}

it('reports a set with no language as unknown, never as the app locale', function (): void {
    $owner = User::factory()->create();
    $set = catalogLanguageSet($owner, null);

    expect($set->language)->toBeNull();

    $catalog = catalogLanguageGet('/api/game-online/catalog?user_id='.$owner->getKey())
        ->assertOk()
        ->json('subjects');

    $bundle = catalogLanguageGet(
        '/api/game-online/content-sets/'.$set->getKey().'?user_id='.$owner->getKey(),
    )->assertOk()->json();

    // Unknown reads as unknown on both paths: normalizeContentLanguage('') is ''
    // and the lobby card's language chip hides itself, where 'de' or 'uz' would
    // advertise a language the set never declared.
    expect($catalog[0]['language'])->toBe('');
    expect($bundle['subject']['language'])->toBe('');
    expect(app()->getLocale())->toBe('de');
});

it('still reports the language a set does declare', function (): void {
    $owner = User::factory()->create();
    $set = catalogLanguageSet($owner, 'ru');

    $catalog = catalogLanguageGet('/api/game-online/catalog?user_id='.$owner->getKey())
        ->assertOk()
        ->json('subjects');

    $bundle = catalogLanguageGet(
        '/api/game-online/content-sets/'.$set->getKey().'?user_id='.$owner->getKey(),
    )->assertOk()->json();

    // The inversion: without this the empty assertions above would also hold for
    // a writer that reported '' for every set.
    expect($catalog[0]['language'])->toBe('ru');
    expect($bundle['subject']['language'])->toBe('ru');
});
