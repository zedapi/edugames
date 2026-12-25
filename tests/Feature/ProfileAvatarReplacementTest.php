<?php

use App\Models\MediaAsset;
use App\Models\Profile;
use App\Models\User;
use App\Services\Profile\ProfileAvatarService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    $this->user = User::factory()->create();
    $this->profile = $this->user->profile()->firstOrCreate([], ['display_name' => 'Ustoz']);
});

afterEach(fn () => Profile::flushEventListeners());

function replacementAvatar(User $user, string $name): MediaAsset
{
    $path = 'avatars/'.$user->getKey().'/'.$name.'.webp';
    Storage::disk('local')->put($path, 'bin');

    return MediaAsset::query()->create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $user->getKey(),
        'disk' => 'local',
        'path' => $path,
        'original_name' => $name.'.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 3,
        'kind' => 'avatar',
    ]);
}

it('removes the avatar the profile holds at the moment of the change', function (string $action): void {
    $first = replacementAvatar($this->user, 'first');
    $second = replacementAvatar($this->user, 'second');
    $this->profile->forceFill(['avatar_media_id' => $first->getKey()])->save();

    $changed = false;
    Profile::retrieved(function (Profile $profile) use (&$changed, $second): void {
        if (! $changed) {
            $changed = true;
            DB::table('profiles')->where('id', $profile->getKey())->update(['avatar_media_id' => $second->getKey()]);
        }
    });

    $service = app(ProfileAvatarService::class);
    $profile = $action === 'replace'
        ? $service->update($this->user, UploadedFile::fake()->image('new.png', 200, 200), [
            'x' => 0, 'y' => 0, 'size' => 200, 'source_width' => 200, 'source_height' => 200,
        ])
        : $service->delete($this->user);

    expect($changed)->toBeTrue()
        ->and(MediaAsset::query()->whereKey($second->getKey())->exists())->toBeFalse()
        ->and(Storage::disk('local')->exists($second->path))->toBeFalse()
        ->and(MediaAsset::query()->whereKeyNot($first->getKey())->pluck('id')->all())
        ->toBe($action === 'replace' ? [$profile->avatar_media_id] : [])
        ->and($profile->avatar_media_id === null)->toBe($action === 'delete');
})->with(['replace', 'delete']);

it('keeps the new avatar when removing the old one fails after the profile was saved', function (): void {
    $first = replacementAvatar($this->user, 'first');
    $this->profile->forceFill(['avatar_media_id' => $first->getKey()])->save();

    MediaAsset::deleting(function (MediaAsset $asset) use ($first): void {
        if ($asset->is($first)) {
            throw new LogicException('not removed');
        }
    });

    expect(fn () => app(ProfileAvatarService::class)->update($this->user, UploadedFile::fake()->image('new.png', 200, 200), [
        'x' => 0, 'y' => 0, 'size' => 200, 'source_width' => 200, 'source_height' => 200,
    ]))->toThrow(LogicException::class);

    $held = MediaAsset::query()->find($this->profile->fresh()->avatar_media_id);

    expect($held?->is($first))->toBeFalse()
        ->and($held?->path)->toBeString()
        ->and(Storage::disk('local')->exists((string) $held?->path))->toBeTrue();
})->after(fn () => MediaAsset::flushEventListeners());

it('removes the uploaded avatar when the profile is not saved', function (): void {
    Profile::saving(fn () => throw new LogicException('not saved'));

    expect(fn () => app(ProfileAvatarService::class)->update($this->user, UploadedFile::fake()->image('new.png', 200, 200), [
        'x' => 0, 'y' => 0, 'size' => 200, 'source_width' => 200, 'source_height' => 200,
    ]))->toThrow(LogicException::class);

    expect(MediaAsset::withTrashed()->count())->toBe(0)
        ->and(Storage::disk('local')->allFiles())->toBe([]);
});
