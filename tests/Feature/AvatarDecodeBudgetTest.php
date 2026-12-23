<?php

use App\Models\User;
use App\Services\Profile\ProfileAvatarService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    Storage::fake('local');
    config()->set('edugames.media.cdn.enabled', false);
    $this->memoryLimit = ini_get('memory_limit');
    $this->path = tempnam(sys_get_temp_dir(), 'avatarbudget');
    (new Process([
        PHP_BINARY, '-d', 'memory_limit=1G', '-r',
        '$i = imagecreatetruecolor(1500, 1500); imagepng($i, $argv[1]);', '--', $this->path,
    ]))->mustRun();
});

afterEach(function (): void {
    ini_set('memory_limit', $this->memoryLimit);
    @unlink($this->path);
});

it('answers a validation error when decoding an avatar would not fit in memory', function (string $entry): void {
    $user = User::factory()->create();
    $service = app(ProfileAvatarService::class);
    $binary = file_get_contents($this->path);
    $file = new UploadedFile($this->path, 'a.png', 'image/png', null, true);
    $crop = ['source_width' => 1500, 'source_height' => 1500, 'x' => 0, 'y' => 0, 'size' => 1500, 'zoom' => 1];

    gc_collect_cycles();
    gc_mem_caches();
    ini_set('memory_limit', (string) (memory_get_usage(true) + 15 * 1024 * 1024));

    try {
        $entry === 'upload' ? $service->update($user, $file, $crop) : $service->updateFromBinary($user, $binary);
        $errors = [];
    } catch (ValidationException $e) {
        $errors = $e->errors();
    } finally {
        ini_set('memory_limit', $this->memoryLimit);
    }

    expect($errors)->toBe(['avatar' => [__('profile.avatar_image_invalid')]]);
})->with(['upload', 'binary']);
