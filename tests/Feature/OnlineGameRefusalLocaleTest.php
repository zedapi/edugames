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

uses(RefreshDatabase::class);

const REFUSAL_LOCALE_SECRET = 'internal-secret-refusal-locale-41';

const REFUSAL_LOCALE_KEYS = [
    'set_not_found' => 'set_not_found',
    'set_not_public' => 'set_not_public',
    'too_few_questions' => 'set_too_small',
    'user_not_found' => 'user_not_found',
];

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

it('answers the realtime server with a code and the unchanged source-locale sentence', function (string $key): void {
    app()->setLocale('de');

    $response = refusalLocaleTrigger($key);
    $error = $response->json('error');

    expect($response->json('error_code'))->toBe(REFUSAL_LOCALE_KEYS[$key]);
    expect($error)->toBe(Lang::get('online-game.internal.'.$key, [], OnlineGameService::CLIENT_SOURCE_LOCALE));
    expect($error)->not->toBe(Lang::get('online-game.internal.'.$key, [], 'de'));
})->with(array_keys(REFUSAL_LOCALE_KEYS));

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
        'online-game.internal.set_not_public',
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

it('pins every refusal the internal API can render with its code', function (): void {
    $service = (string) file_get_contents(base_path('app/Services/Games/OnlineGameService.php'));
    $controller = (string) file_get_contents(base_path('app/Http/Controllers/OnlineGameController.php'));

    $rendered = [];
    foreach ([$service, $controller] as $source) {
        preg_match_all(
            "/clientRefusal\('online-game\.internal\.([a-z_]+)'\),\s*'error_code' => '([a-z_]+)'/",
            $source,
            $matches,
            PREG_SET_ORDER,
        );

        expect(count($matches))->toBe(substr_count($source, "clientRefusal('"));

        foreach ($matches as $match) {
            $rendered[$match[1]] = $match[2];
        }
    }

    ksort($rendered);
    $pinned = REFUSAL_LOCALE_KEYS;
    ksort($pinned);

    expect($rendered)->toBe($pinned);

    foreach (array_values($pinned) as $code) {
        foreach (['uz', 'en', 'ru', 'de', 'es'] as $locale) {
            expect(Lang::has('online-game.errors.'.$code, $locale, false))->toBeTrue();
        }
    }

    expect($service)->not->toContain("__('online-game.");
});
