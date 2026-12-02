<?php

use App\Services\Media\ImageUploadService;
use Illuminate\Http\UploadedFile;

beforeEach(function (): void {
    $this->memoryLimit = ini_get('memory_limit');
});

afterEach(function (): void {
    ini_set('memory_limit', $this->memoryLimit);

    foreach (glob(sys_get_temp_dir().'/imgupload*') ?: [] as $path) {
        @unlink($path);
    }
});

function imageUploadFixture(string $name, int $width, int $height, bool $transparent = false): UploadedFile
{
    $path = tempnam(sys_get_temp_dir(), 'imgupload');
    $script = <<<'PHP'
        [, $path, $width, $height, $transparent, $png] = $argv;
        $image = imagecreatetruecolor((int) $width, (int) $height);
        imagealphablending($image, false);
        imagesavealpha($image, true);
        imagefill($image, 0, 0, $transparent ? imagecolorallocatealpha($image, 0, 0, 0, 127) : imagecolorallocate($image, 30, 120, 200));
        imagefilledrectangle($image, 0, 0, intdiv((int) $width, 2), intdiv((int) $height, 2), imagecolorallocate($image, 240, 80, 20));
        $png ? imagepng($image, $path) : imagejpeg($image, $path, 92);
        PHP;

    $process = new Symfony\Component\Process\Process([
        PHP_BINARY, '-d', 'memory_limit=1G', '-r', $script, '--',
        $path, (string) $width, (string) $height, $transparent ? '1' : '', str_ends_with($name, '.png') ? '1' : '',
    ]);
    $process->mustRun();

    return new UploadedFile($path, $name, null, null, true);
}

function limitMemoryToCurrentUsagePlus(int $headroomBytes): void
{
    gc_collect_cycles();
    gc_mem_caches();
    ini_set('memory_limit', (string) (memory_get_usage(true) + $headroomBytes));
}

it('stores the original instead of exhausting memory when decoding would not fit', function (): void {
    $file = imageUploadFixture('photo.png', 2600, 2600);
    $service = app(ImageUploadService::class);

    limitMemoryToCurrentUsagePlus(20 * 1024 * 1024);
    $payload = $service->prepareUploadedImage($file);
    ini_set('memory_limit', $this->memoryLimit);

    expect($payload['mime_type'])->toBe('image/png')
        ->and($payload['metadata']['optimized_to_webp'])->toBeFalse()
        ->and($payload['binary'])->toBe(file_get_contents($file->getRealPath()));
});

it('still converts a photo the budget admits', function (): void {
    $file = imageUploadFixture('photo.jpg', 3000, 3000);
    $service = app(ImageUploadService::class);

    limitMemoryToCurrentUsagePlus(95 * 1024 * 1024);
    $payload = $service->prepareUploadedImage($file);
    ini_set('memory_limit', $this->memoryLimit);

    expect($payload['mime_type'])->toBe('image/webp')
        ->and($payload['metadata']['optimized_to_webp'])->toBeTrue();
});

it('budgets page-rounded rows for a tall narrow screenshot', function (): void {
    $file = imageUploadFixture('screenshot.png', 1080, 8000);
    $service = app(ImageUploadService::class);

    limitMemoryToCurrentUsagePlus(90 * 1024 * 1024);
    $payload = $service->prepareUploadedImage($file);
    ini_set('memory_limit', $this->memoryLimit);

    expect($payload['mime_type'])->toBe('image/png')
        ->and($payload['metadata']['optimized_to_webp'])->toBeFalse();
});

it('reads the memory limit the way php does', function (string $setting, ?int $bytes): void {
    $read = (new ReflectionMethod(ImageUploadService::class, 'parseMemoryLimit'))->invoke(null, $setting);

    expect($read)->toBe($bytes);
})->with([
    '128M' => ['128M', 128 * 1024 * 1024],
    '512K' => ['512K', 512 * 1024],
    '1G' => ['1G', 1024 ** 3],
    'hex' => ['0x8000000', 134217728],
    'unlimited' => ['-1', null],
]);

it('keeps transparency when a png is converted to webp', function (): void {
    $payload = app(ImageUploadService::class)->prepareUploadedImage(imageUploadFixture('logo.png', 400, 400, transparent: true));

    $webp = imagecreatefromstring($payload['binary']);

    expect($payload['mime_type'])->toBe('image/webp')
        ->and(imagecolorat($webp, 300, 300) >> 24)->toBe(127)
        ->and(imagecolorat($webp, 10, 10) >> 24)->toBe(0);
});

it('keeps transparency when a palette png is converted to webp', function (): void {
    $image = imagecreate(300, 300);
    $clear = imagecolorallocate($image, 0, 0, 0);
    imagecolortransparent($image, $clear);
    $palette = array_map(fn (int $i): int => imagecolorallocate($image, $i, 255 - $i, ($i * 7) % 256), range(1, 200));
    mt_srand(7);
    for ($y = 0; $y < 100; $y++) {
        for ($x = 0; $x < 100; $x++) {
            imagesetpixel($image, $x, $y, $palette[mt_rand(0, 199)]);
        }
    }
    $path = tempnam(sys_get_temp_dir(), 'imgupload');
    imagepng($image, $path);
    imagedestroy($image);

    $payload = app(ImageUploadService::class)->prepareUploadedImage(new UploadedFile($path, 'palette.png', null, null, true));
    $webp = imagecreatefromstring($payload['binary']);

    expect($payload['mime_type'])->toBe('image/webp')
        ->and(imagecolorat($webp, 200, 200) >> 24)->toBe(127)
        ->and(imagecolorat($webp, 10, 10) >> 24)->toBe(0);
});
