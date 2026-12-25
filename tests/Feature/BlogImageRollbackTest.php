<?php

use App\Models\BlogCategory;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Blog\BlogManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;

uses(RefreshDatabase::class);

it('removes the stored picture when the blog category is not saved', function (string $action): void {
    Storage::fake('public');
    $actor = User::factory()->create();
    $service = app(BlogManagementService::class);
    $data = [
        'locale' => 'uz',
        'title' => 'Bo‘lim',
        'slug' => 'bolim',
        'image' => UploadedFile::fake()->image('one.png', 20, 20),
    ];
    $category = $service->createCategory($actor, ['image' => null, 'slug' => 'avvalgi'] + $data);

    BlogCategory::saving(function (): never {
        expect(Storage::disk('public')->allFiles('blog'))->toHaveCount(1);

        throw new LogicException('not saved');
    });

    expect(fn () => $action === 'create'
        ? $service->createCategory($actor, $data)
        : $service->updateCategory($category, $actor, $data))
        ->toThrow(LogicException::class);

    expect(Storage::disk('public')->allFiles('blog'))->toBe([])
        ->and(MediaAsset::withTrashed()->count())->toBe(0);
})->with(['create', 'update'])->after(fn () => BlogCategory::flushEventListeners());
