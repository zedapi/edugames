<?php

use App\Models\MediaAsset;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
});

function validCropPayload(): array
{
    return [
        'x' => 0,
        'y' => 0,
        'size' => 512,
        'zoom' => 1,
        'source_width' => 512,
        'source_height' => 512,
    ];
}

it('rejects a non-image avatar upload', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/api/v1/me/avatar', [
            'avatar' => UploadedFile::fake()->create('resume.pdf', 40, 'application/pdf'),
            'crop' => validCropPayload(),
        ], trustedBrowserUploadHeaders())
        ->assertStatus(422)
        ->assertJsonValidationErrors('avatar');

    expect(MediaAsset::query()->count())->toBe(0);
});

it('rejects a disallowed image type for an avatar', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/api/v1/me/avatar', [
            'avatar' => UploadedFile::fake()->create('anim.gif', 40, 'image/gif'),
            'crop' => validCropPayload(),
        ], trustedBrowserUploadHeaders())
        ->assertStatus(422)
        ->assertJsonValidationErrors('avatar');

    expect(MediaAsset::query()->count())->toBe(0);
});

it('rejects an oversized avatar upload', function (): void {
    config()->set('edugames.media.photo_max_kb', 1);

    $user = User::factory()->create();

    $file = new UploadedFile(
        base_path('tests/Fixtures/avatar-fixture.png'),
        'avatar.png',
        'image/png',
        null,
        true,
    );

    $this->actingAs($user)
        ->post('/api/v1/me/avatar', [
            'avatar' => $file,
            'crop' => validCropPayload(),
        ], trustedBrowserUploadHeaders())
        ->assertStatus(422)
        ->assertJsonValidationErrors('avatar');

    expect(MediaAsset::query()->count())->toBe(0);
});

it('rejects a corrupted avatar that only claims to be a jpeg', function (): void {
    $user = User::factory()->create();

    // Passes the mimetypes rule (reports image/jpeg) but is not a decodable image,
    // so the service-side getimagesize inspection must reject it as a 422.
    $this->actingAs($user)
        ->post('/api/v1/me/avatar', [
            'avatar' => UploadedFile::fake()->create('broken.jpg', 40, 'image/jpeg'),
            'crop' => validCropPayload(),
        ], trustedBrowserUploadHeaders())
        ->assertStatus(422)
        ->assertJsonValidationErrors('avatar');

    expect(MediaAsset::query()->count())->toBe(0);
});

it('rejects a non-image game question image upload', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games/questions/image/upload', [
            'image' => UploadedFile::fake()->create('doc.pdf', 40, 'application/pdf'),
        ])
        ->assertStatus(422)
        ->assertJsonPath('errors.image.0', fn (?string $message): bool => is_string($message) && $message !== '');

    expect(MediaAsset::query()->count())->toBe(0);
});

it('rejects a corrupted game question image upload', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games/questions/image/upload', [
            'image' => UploadedFile::fake()->create('broken.png', 40, 'image/png'),
        ])
        ->assertStatus(422);

    expect(MediaAsset::query()->count())->toBe(0);
});

it('blocks a banned user from uploading a game question image', function (): void {
    $user = User::factory()->create();
    $user->forceFill(['is_ban' => true])->save();

    // A global banned-user guard intercepts and redirects before the controller's
    // own 403 fallback; either way no media is written.
    $this->actingAs($user)
        ->post('/uz/games/questions/image/upload', [
            'image' => UploadedFile::fake()->image('photo.png', 640, 640),
        ])
        ->assertRedirect();

    expect(MediaAsset::query()->count())->toBe(0);
});

it('rejects a non-image game cover image upload', function (): void {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->post('/uz/games/cover-image/upload', [
            'image' => UploadedFile::fake()->create('doc.pdf', 40, 'application/pdf'),
        ])
        ->assertStatus(422);

    expect(MediaAsset::query()->count())->toBe(0);
});
