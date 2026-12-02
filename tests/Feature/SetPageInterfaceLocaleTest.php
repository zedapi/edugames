<?php

use App\Models\ContentSet;
use App\Models\EducationGrade;
use App\Models\User;
use App\Services\Games\GameContentService;
use Database\Seeders\EducationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['edugames.seo.index' => true]);
    $this->seed(EducationSeeder::class);
    Storage::fake('local');
});

function uzbekPublicSet(): ContentSet
{
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_TUG_OF_WAR, ['title' => 'Matematika']);
    $gradeId = (int) EducationGrade::query()->where('number', 5)->value('id');

    $set->forceFill([
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'language' => 'uz',
        'grade_id' => $gradeId,
        'config' => array_merge((array) $set->config, ['grade_ids' => [$gradeId]]),
    ])->save();

    auth()->logout();

    return $set->fresh();
}

it('renders a set page interface in the reader language while the address stays the set language', function (): void {
    $set = uzbekPublicSet();

    $response = $this->withCookie('locale', 'ru')->get('/uz/games/'.$set->uuid);

    $response->assertOk()->assertHeader('Content-Language', 'ru');

    $html = $response->getContent();

    expect($html)->toContain('<html lang="ru"')
        ->and($html)->toContain(e(trans('navigation.change_language', [], 'ru')))
        ->and($html)->not->toContain(e(trans('navigation.change_language', [], 'uz')));
});

it('does not adopt a set address as the reader language', function (): void {
    $set = uzbekPublicSet();

    $this->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertCookieMissing('locale');

    $this->withCookie('locale', 'ru')
        ->get('/uz/games/'.$set->uuid)
        ->assertOk()
        ->assertCookieMissing('locale');
});

it('keeps a set page in the set language for a reader who never chose one', function (): void {
    $set = uzbekPublicSet();

    $html = $this->get('/uz/games/'.$set->uuid)->assertOk()->getContent();

    expect($html)->toContain('<html lang="uz"')
        ->and($html)->toContain(e(trans('navigation.change_language', [], 'uz')));
});

it('follows the signed-in reader own locale on a set page', function (): void {
    $set = uzbekPublicSet();
    $reader = User::factory()->create(['locale' => 'ru']);

    $html = $this->actingAs($reader)->get('/uz/games/'.$set->uuid)->assertOk()->getContent();

    expect($html)->toContain('<html lang="ru"')
        ->and($html)->toContain(e(trans('navigation.change_language', [], 'ru')));
});

it('offers the language control on a set page without a second address for the set', function (): void {
    $set = uzbekPublicSet();

    $html = $this->get('/uz/games/'.$set->uuid)->assertOk()->getContent();

    expect($html)->toContain(e(trans('navigation.change_language', [], 'uz')))
        ->and($html)->toContain(url('/uz/games/'.$set->uuid))
        ->and($html)->not->toContain('/ru/games/'.$set->uuid)
        ->and($html)->not->toContain('/en/games/'.$set->uuid);
});

it('gives a guest on a set page somewhere to persist the choice, and nowhere else', function (): void {
    $set = uzbekPublicSet();

    $setPage = $this->get('/uz/games/'.$set->uuid)->assertOk()->getContent();
    $hub = $this->get('/uz/games/tug-of-war')->assertOk()->getContent();

    // Escaped as @js writes it into the Alpine attribute, or both assertions are no-ops.
    expect($setPage)->toContain('api\/v1\/locale')
        ->and($hub)->not->toContain('api\/v1\/locale');
});

it('keeps the reader language when the set page loads a locale-prefixed sub-resource', function (): void {
    $set = uzbekPublicSet();

    $this->withCookie('locale', 'ru')->get('/uz/games/'.$set->uuid)->assertOk();

    // The page builds this from the set's language, so its address is not a choice either.
    $this->withCookie('locale', 'ru')
        ->get('/uz/games/tug-of-war/'.$set->uuid.'/questions')
        ->assertOk()
        ->assertCookieMissing('locale');
});

it('lets no query parameter steer a set page or its stored language', function (): void {
    $set = uzbekPublicSet();

    $response = $this->withCookie('locale', 'ru')->get('/uz/games/'.$set->uuid.'?locale=de');

    $response->assertOk()->assertCookieMissing('locale');

    expect($response->getContent())->toContain(e(trans('navigation.change_language', [], 'ru')))
        ->and($response->getContent())->not->toContain(e(trans('navigation.change_language', [], 'de')));
});

it('keeps a set page in the set language against an Accept-Language header alone', function (): void {
    $set = uzbekPublicSet();

    $response = $this->withHeader('Accept-Language', 'ru-RU,ru;q=0.9')->get('/uz/games/'.$set->uuid);

    $response->assertOk()->assertHeader('Content-Language', 'uz')->assertCookieMissing('locale');

    expect($response->getContent())->toContain(e(trans('navigation.change_language', [], 'uz')));
});

it('keeps a play page set link on the set own address whatever the reader language', function (): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, GameContentService::GAME_MATCH_PAIRS, ['title' => 'Juftliklar']);
    $set->forceFill([
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'language' => 'uz',
    ])->save();
    auth()->logout();

    $html = $this->withCookie('locale', 'ru')
        ->get('/uz/games/match-pairs/'.$set->uuid)
        ->assertOk()
        ->getContent();

    expect($html)->toContain('/uz/games/'.$set->uuid)
        ->and($html)->not->toContain('/ru/games/'.$set->uuid);
});

it('tells a cache that a set page varies by cookie', function (): void {
    $set = uzbekPublicSet();

    $response = $this->get('/uz/games/'.$set->uuid)->assertOk();

    expect($response->headers->get('Vary'))->toContain('Cookie');

    // A page whose language is its address does not need it.
    expect((string) $this->get('/uz/pricing')->assertOk()->headers->get('Vary'))->not->toContain('Cookie');
});

it('keeps a hub card set link on the set own address', function (): void {
    $set = uzbekPublicSet();

    $html = $this->get('/ru/games/tug-of-war')->assertOk()->getContent();

    expect($html)->toContain('/uz/games/'.$set->uuid)
        ->and($html)->not->toContain('/ru/games/'.$set->uuid);
});

it('keeps every content-set route in the set language against an Accept-Language header', function (string $game, string $slug): void {
    $owner = User::factory()->create();
    $set = GameSetFactory::create($owner, $game, ['title' => 'Sinov to\'plami']);
    $set->forceFill([
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'status' => 'published',
        'language' => 'uz',
    ])->save();
    auth()->logout();

    $this->withHeader('Accept-Language', 'ru-RU,ru;q=0.9')
        ->get('/uz/games/'.$slug.'/'.$set->uuid)
        ->assertOk()
        ->assertHeader('Content-Language', 'uz');
})->with([
    [GameContentService::GAME_TUG_OF_WAR, 'tug-of-war'],
    [GameContentService::GAME_BARABAN, 'baraban'],
    [GameContentService::GAME_MATCH_PAIRS, 'match-pairs'],
    [GameContentService::GAME_GROUPING, 'grouping'],
    [GameContentService::GAME_JEOPARDY, 'jeopardy'],
    [GameContentService::GAME_TICKETS, 'tickets'],
    [GameContentService::GAME_TRUE_FALSE, 'true-false'],
]);

it('records a language only from a navigation the reader made', function (): void {
    $set = uzbekPublicSet();

    // The hub the reader came from is where a guest's choice is written at all.
    $this->get('/ru/games/tug-of-war')->assertOk()->assertCookie('locale', 'ru');

    // A pre-rename sub-endpoint answers 308, which is `text/html` and is not a navigation.
    $this->withCookie('locale', 'ru')
        ->get('/uz/games/'.$set->uuid.'/tug-of-war/questions')
        ->assertStatus(308)
        ->assertCookieMissing('locale');

    // A query parameter is a statement about one response, so it is never stored: the root
    // answers a redirect built from it and records nothing.
    $this->withCookie('locale', 'ru')
        ->get('/?locale=de')
        ->assertRedirect()
        ->assertCookieMissing('locale');

    // Nor on a page that is a navigation but carries no locale in its address at all.
    $this->withCookie('locale', 'ru')
        ->get('/email/unsubscribe/not-a-token?locale=de')
        ->assertNotFound()
        ->assertCookieMissing('locale');
});

it('still takes the language from the address outside a set page', function (): void {
    $html = $this->withCookie('locale', 'ru')->get('/uz/pricing')->assertOk()->getContent();

    expect($html)->toContain('<html lang="uz"')
        ->and($html)->toContain(e(trans('navigation.change_language', [], 'uz')));
});
