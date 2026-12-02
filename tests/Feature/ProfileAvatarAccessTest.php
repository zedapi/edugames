<?php

use App\Models\MediaAsset;
use App\Models\Profile;
use App\Models\User;
use App\Support\UserProfileData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

it('serves avatars through clean image urls without exposing media asset ids or file extensions', function () {
    $user = User::factory()->create();

    Storage::disk('local')->put('avatars/'.$user->getKey().'/avatar.webp', 'avatar');

    $asset = MediaAsset::query()->create([
        'user_id' => $user->getKey(),
        'disk' => 'local',
        'path' => 'avatars/'.$user->getKey().'/avatar.webp',
        'original_name' => 'avatar.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 6,
        'kind' => 'avatar',
    ]);

    Profile::query()->create([
        'user_id' => $user->getKey(),
        'avatar_media_id' => $asset->getKey(),
        'display_name' => $user->name,
        'locale' => 'uz',
    ]);

    $url = UserProfileData::avatarUrl($user);

    expect($url)
        ->toStartWith('/uz/images/'.$asset->uuid)
        ->not->toContain('.webp')
        ->not->toContain('/users/'.$user->getKey().'/')
        ->not->toContain('/profile/avatar/'.$asset->getKey());

    expect($url)->not->toMatch('#/images/'.$asset->getKey().'(?:$|[/?])#');

    $response = $this->get($url)
        ->assertOk();

    expect((string) $response->headers->get('cache-control'))
        ->toContain('public')
        ->toContain('immutable');
});

it('rejects tampered signed avatar urls', function () {
    $this->get('/avatar/1/avatar.webp?signature=invalid')
        ->assertForbidden();
});

it('returns refreshed temporary avatar urls for the authenticated user', function () {
    $user = User::factory()->create();

    Storage::disk('local')->put('avatars/'.$user->getKey().'/refresh.webp', 'avatar');

    $asset = MediaAsset::query()->create([
        'user_id' => $user->getKey(),
        'disk' => 'local',
        'path' => 'avatars/'.$user->getKey().'/refresh.webp',
        'original_name' => 'refresh.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 6,
        'kind' => 'avatar',
    ]);

    Profile::query()->create([
        'user_id' => $user->getKey(),
        'avatar_media_id' => $asset->getKey(),
        'display_name' => $user->name,
        'locale' => 'uz',
    ]);

    $response = $this->actingAs($user)
        ->get('/api/v1/users/'.$user->getKey().'/avatar-url');

    $response->assertOk();

    expect($response->json('data.avatar.url'))
        ->toStartWith('/uz/images/'.$asset->uuid)
        ->not->toContain('.webp');
});

it('never resolves another account avatar through the user segment', function () {
    $viewer = User::factory()->create();
    $target = User::factory()->create();

    Storage::disk('local')->put('avatars/'.$target->getKey().'/secret.webp', 'avatar');

    $asset = MediaAsset::query()->create([
        'user_id' => $target->getKey(),
        'disk' => 'local',
        'path' => 'avatars/'.$target->getKey().'/secret.webp',
        'original_name' => 'secret.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 6,
        'kind' => 'avatar',
    ]);

    Profile::query()->create([
        'user_id' => $target->getKey(),
        'avatar_media_id' => $asset->getKey(),
        'display_name' => $target->name,
        'locale' => 'uz',
    ]);

    $response = $this->actingAs($viewer)
        ->get('/api/v1/users/'.$target->getKey().'/avatar-url');

    $response->assertOk();

    // The endpoint is self-scoped: the {user} segment is ignored, so a viewer can
    // never confirm the existence of, or resolve, another account's avatar.
    expect($response->json('data.avatar.url'))
        ->not->toContain($asset->uuid)
        ->toBe(UserProfileData::avatarUrl($viewer));
});

it('keeps the legacy avatar route owner-only', function () {
    $owner = User::factory()->create();
    $viewer = User::factory()->create();

    Storage::disk('local')->put('avatars/'.$owner->getKey().'/legacy.webp', 'avatar');

    $asset = MediaAsset::query()->create([
        'user_id' => $owner->getKey(),
        'disk' => 'local',
        'path' => 'avatars/'.$owner->getKey().'/legacy.webp',
        'original_name' => 'legacy.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 6,
        'kind' => 'avatar',
    ]);

    Profile::query()->create([
        'user_id' => $owner->getKey(),
        'avatar_media_id' => $asset->getKey(),
        'display_name' => $owner->name,
        'locale' => 'uz',
    ]);

    $this->actingAs($owner)
        ->get('/uz/profile/avatar/'.$asset->getKey())
        ->assertOk();

    $this->actingAs($viewer)
        ->get('/uz/profile/avatar/'.$asset->getKey())
        ->assertNotFound();
});

it('stores uploaded avatars in the optimized output format when available', function (string $filename, string $mimeType, string $extension) {
    Storage::fake('local');

    $user = User::factory()->create();
    $file = new UploadedFile(
        base_path('tests/Fixtures/'.$filename),
        $filename,
        $mimeType,
        null,
        true,
    );

    $this->actingAs($user)
        ->post('/api/v1/me/avatar', [
            'avatar' => $file,
            'crop' => [
                'x' => 0,
                'y' => 0,
                'size' => 512,
                'zoom' => 1,
                'source_width' => 512,
                'source_height' => 512,
            ],
        ], trustedBrowserUploadHeaders())
        ->assertOk()
        ->assertJsonPath('data.avatar.has_avatar', true);

    $asset = $user->refresh()->profile()->with('avatar')->firstOrFail()->avatar;
    $expectsWebp = function_exists('imagewebp');
    $expectedMime = $expectsWebp ? 'image/webp' : $mimeType;
    $expectedExtension = $expectsWebp ? 'webp' : $extension;

    expect($asset)->not->toBeNull()
        ->and($asset->mime_type)->toBe($expectedMime)
        ->and($asset->path)->toEndWith('.'.$expectedExtension);

    Storage::disk('local')->assertExists($asset->path);
})->with([
    ['avatar-fixture.jpg', 'image/jpeg', 'jpg'],
    ['avatar-fixture.png', 'image/png', 'png'],
]);
