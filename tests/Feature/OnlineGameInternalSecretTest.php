<?php

use App\Models\ContentSet;
use App\Models\User;
use App\Services\Games\GameContentService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Cache::flush();
    config()->set('edugames.game_online.internal_secret', 'test-internal-secret-abc');
    config()->set('edugames.game_online.token_secret', 'test-token-secret-xyz');
});

it('rejects catalog requests that omit the internal secret header', function (): void {
    $user = User::factory()->create();

    $this->withHeaders(['X-Game-Online-User-Id' => (string) $user->getKey()])
        ->get('/api/game-online/catalog')
        ->assertForbidden();
});

it('rejects catalog requests with a wrong internal secret', function (): void {
    $user = User::factory()->create();

    $this->withHeaders([
        'X-Game-Online-Secret' => 'wrong-secret',
        'X-Game-Online-User-Id' => (string) $user->getKey(),
    ])
        ->get('/api/game-online/catalog')
        ->assertForbidden();
});

it('accepts catalog requests with the correct internal secret', function (): void {
    $user = User::factory()->create();

    ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $user->getKey(),
        'title' => 'My Set',
        'type' => GameContentService::SET_TYPE,
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'status' => 'published',
        'language' => 'uz',
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);

    $this->withHeaders(['X-Game-Online-Secret' => 'test-internal-secret-abc'])
        ->getJson('/api/game-online/catalog?user_id='.$user->getKey())
        ->assertOk()
        ->assertJsonPath('ok', true);
});

it('rejects content-set requests that omit the internal secret header', function (): void {
    $user = User::factory()->create();

    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $user->getKey(),
        'title' => 'My Set',
        'type' => GameContentService::SET_TYPE,
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'status' => 'published',
        'language' => 'uz',
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);

    $this->get('/api/game-online/content-sets/'.$set->getKey())
        ->assertForbidden();
});

it('rejects content-set requests with a wrong internal secret', function (): void {
    $user = User::factory()->create();

    $set = ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $user->getKey(),
        'title' => 'My Set',
        'type' => GameContentService::SET_TYPE,
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'status' => 'published',
        'language' => 'uz',
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);

    $this->withHeaders([
        'X-Game-Online-Secret' => 'bad-value',
        'X-Game-Online-User-Id' => (string) $user->getKey(),
    ])
        ->get('/api/game-online/content-sets/'.$set->getKey())
        ->assertForbidden();
});

it('treats an empty configured secret as always-forbidden (misconfiguration guard)', function (): void {
    config()->set('edugames.game_online.internal_secret', '');

    $user = User::factory()->create();

    $this->withHeaders([
        'X-Game-Online-Secret' => '',
        'X-Game-Online-User-Id' => (string) $user->getKey(),
    ])
        ->get('/api/game-online/catalog')
        ->assertForbidden();
});

it('rejects a correct-secret request from an IP outside the configured allowlist', function (): void {
    // The test client connects from 127.0.0.1, which is NOT in this allowlist.
    config()->set('edugames.game_online.internal_allowlist', '10.0.0.1');

    $user = User::factory()->create();

    $this->withHeaders(['X-Game-Online-Secret' => 'test-internal-secret-abc'])
        ->getJson('/api/game-online/catalog?user_id='.$user->getKey())
        ->assertForbidden();
});

it('accepts a correct-secret request from an IP inside the configured allowlist', function (): void {
    config()->set('edugames.game_online.internal_allowlist', '127.0.0.1, ::1');

    $user = User::factory()->create();

    ContentSet::query()->create([
        'public_id' => (string) Str::ulid(),
        'uuid' => (string) Str::uuid(),
        'owner_id' => $user->getKey(),
        'title' => 'My Set',
        'type' => GameContentService::SET_TYPE,
        'visibility' => GameContentService::VISIBILITY_PRIVATE,
        'status' => 'published',
        'language' => 'uz',
        'config' => ['game_key' => GameContentService::GAME_TUG_OF_WAR],
    ]);

    $this->withHeaders(['X-Game-Online-Secret' => 'test-internal-secret-abc'])
        ->getJson('/api/game-online/catalog?user_id='.$user->getKey())
        ->assertOk()
        ->assertJsonPath('ok', true);
});
