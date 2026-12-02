<?php

use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Support\PlayCount;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('groups thousands with a non-breaking space and keeps the plural form', function (string $locale, int $count, string $expected): void {
    app()->setLocale($locale);

    expect(PlayCount::label($count))->toBe($expected);
})->with([
    'uz thousands' => ['uz', 55679, "55\u{00A0}679 marta o'ynalgan"],
    'uz millions' => ['uz', 1846966, "1\u{00A0}846\u{00A0}966 marta o'ynalgan"],
    'uz small' => ['uz', 7, "7 marta o'ynalgan"],
    'en thousands' => ['en', 55679, "Played 55\u{00A0}679 times"],
    'ru few' => ['ru', 55673, "Сыграно 55\u{00A0}673 раза"],
    'ru one' => ['ru', 1, 'Сыграно 1 раз'],
]);

it('renders the grouped play count on a hub card', function (): void {
    $owner = User::factory()->create();
    ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $owner->getKey(),
        'title' => 'Popular set',
        'type' => GameContentService::SET_TYPE,
        'visibility' => 'public',
        'status' => 'published',
        'language' => 'uz',
        'items_count' => 1,
        'plays_count' => 55679,
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);

    $this->get('/uz/games/tug-of-war?tab=public')
        ->assertOk()
        ->assertSee("55\u{00A0}679", false)
        ->assertDontSee('55679 marta', false);
});
