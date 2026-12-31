<?php

use App\Enums\EmailNotificationCategory;
use App\Models\User;
use App\Models\UserAuditLog;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Tests\Support\GameSetFactory;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config(['edugames.seo.index' => true]);
    Storage::fake('local');
    Cache::flush();
});

it('keeps a hidden set refusal in the audit trail as the denial it is', function (string $status): void {
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_TUG_OF_WAR);
    $set->forceFill(['status' => $status])->save();
    $stranger = User::factory()->create();
    $denials = fn () => UserAuditLog::query()
        ->where('user_id', $stranger->getKey())
        ->where('action', 'security.authorization.denied')
        ->get();

    $this->actingAs($stranger)->get('/uz/games/'.Str::uuid())->assertNotFound();

    expect($denials())->toHaveCount(0);

    $this->actingAs($stranger)->get('/uz/games/'.$set->uuid)->assertNotFound();
    $this->actingAs($stranger)->get('/uz/games/'.$set->uuid)->assertNotFound();

    expect($denials())->toHaveCount(1)
        ->and($denials()->first()->status_code)->toBe(403)
        ->and($denials()->first()->path)->toBe('{locale}/games/{contentSet}');
})->with(['published', 'draft']);

it('leaves no denial behind a visitor who was let in', function (): void {
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_TUG_OF_WAR, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
    ]);

    $this->actingAs(User::factory()->create())->get('/uz/games/'.$set->uuid)->assertOk();

    expect(UserAuditLog::query()->where('action', 'security.authorization.denied')->count())->toBe(0);
});

it('keeps every refusal page out of the index and out of any language cluster', function (int $status): void {
    Route::post('/refusal-probe', fn () => abort($status))->middleware('web');

    $response = $status === 404 ? $this->get('/uz/no-such-page-for-this-case') : $this->post('/refusal-probe');

    $response->assertStatus($status)
        ->assertSee('/images/error/'.$status.'.svg', false)
        ->assertSee('<meta name="robots" content="noindex, nofollow, noarchive">', false)
        ->assertDontSee('hreflang=', false);
})->with([403, 404, 429]);

it('keeps an expired e-mail link out of the index and out of any language cluster', function (): void {
    $url = URL::temporarySignedRoute('email.unsubscribe', now()->subMinute(), [
        'user' => User::factory()->create()->getKey(),
        'category' => EmailNotificationCategory::Updates->value,
    ]);

    $this->get($url)
        ->assertForbidden()
        ->assertViewIs('pages.email.link-expired')
        ->assertSee('<meta name="robots" content="noindex, nofollow, noarchive">', false)
        ->assertDontSee('hreflang=', false);
});

it('leaves an ordinary page indexable inside its language cluster', function (): void {
    $this->get('/uz/about')
        ->assertOk()
        ->assertSee('<meta name="robots" content="index, follow', false)
        ->assertSee('hreflang="ru" href="http://localhost/ru/about"', false)
        ->assertSee('hreflang="x-default" href="http://localhost/uz/about"', false);
});

it('appends the page to a title that does not end with the site name', function (int $page, string $title): void {
    $html = view('partials.seo', ['seo' => [
        'title' => 'Savollar',
        'page' => new LengthAwarePaginator([], 10, 5, $page),
    ]])->render();

    expect($html)->toContain('<title>'.$title.'</title>');
})->with([[1, 'Savollar'], [2, 'Savollar — Sahifa 2']]);

it('links a ticket game to the set in the language of the set', function (): void {
    $set = GameSetFactory::create(User::factory()->create(), GameContentService::GAME_TICKETS, [
        'visibility' => GameContentService::VISIBILITY_PUBLIC,
        'language' => 'ru',
    ]);
    auth()->logout();

    $html = (string) $this->withCookie('locale', 'uz')
        ->get('/ru/games/tickets/'.$set->uuid)
        ->assertOk()
        ->assertSee('<html lang="uz"', false)
        ->getContent();

    expect(substr_count($html, 'href="/ru/games/'.$set->uuid.'"'))->toBe(2)
        ->and($html)->not->toContain('/uz/games/'.$set->uuid);
});
