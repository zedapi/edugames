<?php

use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\OnlineGameService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Lang;
use Illuminate\Support\Str;

/**
 * The internal game API answers the Node server, never a browser: `routes/api.php`
 * is the stateless `api` group, so no request carries a locale and `__()` renders
 * every refusal in `app.locale`. The browser is what localises them — translateText()
 * (resources/game-online/script.js) looks the sentence up in the `js` map, whose keys
 * are the Uzbek sentences. These cases hold the two halves together: the wire string
 * stays in the source locale, and every locale's map can answer it.
 */
uses(RefreshDatabase::class);

const REFUSAL_LOCALE_SECRET = 'internal-secret-refusal-locale-41';

/** Every refusal this API hands the realtime server, which acks it to a player. */
const REFUSAL_LOCALE_KEYS = [
    'set_not_found',
    'set_not_public',
    'too_few_questions',
    'user_not_found',
];

const REFUSAL_LOCALE_ALL = ['uz', 'en', 'ru', 'de', 'es'];

beforeEach(function (): void {
    Cache::flush();
    config()->set('edugames.game_online.internal_secret', REFUSAL_LOCALE_SECRET);
    config()->set('edugames.game_online.internal_allowlist', '');
});

function refusalLocaleSet(User $owner, string $visibility, int $questionCount = 2): ContentSet
{
    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => 'Refusal locale set',
        'type' => GameContentService::SET_TYPE,
        'visibility' => $visibility,
        'status' => 'published',
        'language' => 'uz',
        'config' => [
            'game_key' => GameContentService::GAME_TUG_OF_WAR,
            'supported_games' => [GameContentService::GAME_TUG_OF_WAR],
        ],
    ]);

    foreach (range(1, max(1, $questionCount)) as $index) {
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

function refusalLocaleGet(string $url): Illuminate\Testing\TestResponse
{
    return test()
        ->withHeaders(['X-Game-Online-Secret' => REFUSAL_LOCALE_SECRET])
        ->getJson($url);
}

/** Drives the one branch of the bundle endpoint that answers with $key. */
function refusalLocaleTrigger(string $key): Illuminate\Testing\TestResponse
{
    $owner = User::factory()->create();

    return match ($key) {
        'set_not_public' => refusalLocaleGet(refusalLocaleUrl(
            refusalLocaleSet($owner, GameContentService::VISIBILITY_PRIVATE),
            $owner,
            '&public_room=1',
        ))->assertStatus(422),
        'set_not_found' => refusalLocaleGet(refusalLocaleUrl(
            refusalLocaleSet($owner, GameContentService::VISIBILITY_PUBLIC),
            User::factory()->create(),
        ))->assertStatus(422),
        'too_few_questions' => refusalLocaleGet(refusalLocaleUrl(
            refusalLocaleSet($owner, GameContentService::VISIBILITY_PUBLIC, 1),
            $owner,
        ))->assertStatus(422),
        'user_not_found' => refusalLocaleGet(
            '/api/game-online/content-sets/'
            .refusalLocaleSet($owner, GameContentService::VISIBILITY_PUBLIC)->getKey()
            .'?user_id='.($owner->getKey() + 90000),
        )->assertStatus(404),
    };
}

function refusalLocaleUrl(ContentSet $set, User $user, string $extra = ''): string
{
    return '/api/game-online/content-sets/'.$set->getKey().'?user_id='.$user->getKey().$extra;
}

it('answers the realtime server in the locale the browser map is keyed by', function (string $key): void {
    app()->setLocale('de');

    $error = refusalLocaleTrigger($key)->json('error');

    // German is the request locale, so the German sentence is what __() returns and
    // what a browser map keyed by Uzbek cannot look up. That is the boundary.
    expect($error)->toBe(Lang::get('online-game.errors.'.$key, [], OnlineGameService::CLIENT_SOURCE_LOCALE));
    expect($error)->not->toBe(Lang::get('online-game.errors.'.$key, [], 'de'));
})->with(REFUSAL_LOCALE_KEYS);

it('caches one bundle for every locale', function (): void {
    $owner = User::factory()->create();
    $set = refusalLocaleSet($owner, GameContentService::VISIBILITY_PRIVATE);
    $service = app(OnlineGameService::class);

    app()->setLocale('en');
    $first = $service->questionBundleForUser($owner, (int) $set->getKey(), true);

    app()->setLocale('ru');
    $second = $service->questionBundleForUser($owner, (int) $set->getKey(), true);

    // The cached entry carries a rendered sentence, so a locale in it would need a
    // locale in the key — a second writer for questionBundleCacheKey(), and three
    // flush sites forgetting keys nothing writes.
    expect($first['error'])->toBe(Lang::get(
        'online-game.errors.set_not_public',
        [],
        OnlineGameService::CLIENT_SOURCE_LOCALE,
    ));
    expect($second)->toBe($first);
    expect(Cache::get(OnlineGameService::questionBundleCacheKey(
        (int) $set->getKey(),
        (int) $owner->getKey(),
        true,
    )))->toBe($first);
});

it('translates every internal-API refusal in all five locales', function (): void {
    foreach (REFUSAL_LOCALE_ALL as $locale) {
        $map = Lang::get('online-game.js', [], $locale);

        foreach (REFUSAL_LOCALE_KEYS as $key) {
            $sentence = Lang::get('online-game.errors.'.$key, [], OnlineGameService::CLIENT_SOURCE_LOCALE);

            expect($map)->toHaveKey($sentence);
            expect($map[$sentence])->toBe(Lang::get('online-game.errors.'.$key, [], $locale));

            if ($locale === OnlineGameService::CLIENT_SOURCE_LOCALE) {
                continue;
            }

            // ru, de and es are array_replace_recursive over en, so an entry added to
            // en alone reads green on the merged array while three locales display
            // English; only the locale's own sentence proves its override exists.
            expect($map[$sentence])->not->toBe($sentence);
        }
    }
});

it('pins every refusal the internal API can render', function (): void {
    $service = (string) file_get_contents(base_path('app/Services/Games/OnlineGameService.php'));
    $controller = (string) file_get_contents(base_path('app/Http/Controllers/OnlineGameController.php'));

    $rendered = [];
    foreach ([$service, $controller] as $source) {
        preg_match_all("/clientRefusal\('online-game\.errors\.([a-z_]+)'\)/", $source, $matches);
        $rendered = array_merge($rendered, $matches[1]);
    }

    $rendered = array_values(array_unique($rendered));
    sort($rendered);

    $pinned = REFUSAL_LOCALE_KEYS;
    sort($pinned);

    // A refusal added to this API without an entry above ships untranslated to four
    // locales, and a pin whose key left the code covers nothing.
    expect($rendered)->toBe($pinned);

    // The service answers only the internal API, so a refusal it still renders with
    // __() would travel in app.locale and miss the browser map.
    expect($service)->not->toContain("__('online-game.");
});
