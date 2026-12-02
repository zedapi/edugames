<?php

use App\Models\MediaAsset;
use App\Models\OnlineQuizQuestion;
use App\Models\Profile;
use App\Models\User;
use App\Services\Auth\GoogleProfileAvatarService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function cdnAsset(User $user, string $kind, array $metadata = []): MediaAsset
{
    return MediaAsset::query()->create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->getKey(),
        'disk' => 'cdn',
        'path' => 'cdn/'.Str::uuid(),
        'original_name' => 'image.jpg',
        'mime_type' => 'image/jpeg',
        'size_bytes' => 1024,
        'kind' => $kind,
        'metadata' => ['cdn' => ['uuid' => (string) Str::uuid()], ...$metadata],
    ]);
}

it('keeps a returning Google sign-in alive when the stored avatar lives on the CDN', function (): void {
    Http::fake();
    $picture = 'https://lh3.googleusercontent.com/a/returning-teacher';
    $user = User::factory()->create();
    $avatar = cdnAsset($user, 'avatar', ['source' => 'google', 'source_picture' => $picture]);
    Profile::query()->create(['user_id' => $user->getKey(), 'avatar_media_id' => $avatar->getKey(), 'display_name' => 'Teacher']);

    Log::spy();

    $synced = app(GoogleProfileAvatarService::class)->sync($user->fresh(), ['picture' => $picture, 'sub' => '1001']);

    expect($synced)->toBeFalse();
    Http::assertNothingSent();
    Log::shouldNotHaveReceived('warning');
});

it('never lets an avatar on an unconfigured disk break a Google sign-in', function (): void {
    Http::fake();
    $picture = 'https://lh3.googleusercontent.com/a/stranded-avatar';
    $user = User::factory()->create();
    $avatar = MediaAsset::query()->create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->getKey(),
        'disk' => 'retired-disk',
        'path' => 'avatars/x.jpg',
        'original_name' => 'x.jpg',
        'mime_type' => 'image/jpeg',
        'size_bytes' => 1024,
        'kind' => 'avatar',
        'metadata' => ['source' => 'google', 'source_picture' => $picture],
    ]);
    Profile::query()->create(['user_id' => $user->getKey(), 'avatar_media_id' => $avatar->getKey(), 'display_name' => 'Teacher']);

    expect(app(GoogleProfileAvatarService::class)->sync($user->fresh(), ['picture' => $picture, 'sub' => '1002']))->toBeFalse();
});

it('resolves an online-quiz image stored on the CDN instead of probing a local disk', function (): void {
    $user = User::factory()->create();
    $media = cdnAsset($user, 'online-quiz-question');
    $question = new OnlineQuizQuestion(['image_media_id' => $media->getKey()]);
    $question->setRelation('imageMedia', $media);
    $question->setRelation('subject', null);

    expect($question->image_url)->toBeString()->not->toBe('');
});
