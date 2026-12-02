<?php

use App\Filament\Resources\BlogPosts\Pages\ListBlogPosts;
use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Blog\BlogManagementService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function createDeletableBlogPost(User $author): BlogPost
{
    $asset = MediaAsset::query()->create([
        'user_id' => $author->getKey(),
        'disk' => 'public',
        'path' => 'blog/blog-cover/'.Str::lower((string) Str::ulid()).'.webp',
        'original_name' => 'cover.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 10,
        'kind' => 'blog-cover',
    ]);

    return BlogPost::query()->create([
        'public_id' => (string) Str::ulid(),
        'translation_key' => (string) Str::ulid(),
        'author_id' => $author->getKey(),
        'category_id' => null,
        'locale' => 'uz',
        'title' => 'O`chiriladigan maqola',
        'slug' => 'ochiriladigan-maqola-'.Str::lower((string) Str::ulid()),
        'excerpt' => 'Qisqacha mazmun',
        'content' => '<p>Matn</p>',
        'cover_image_media_id' => $asset->getKey(),
        'views_count' => 0,
        'is_featured' => false,
        'is_published' => true,
        'published_at' => now()->subHour(),
        'meta_title' => null,
        'meta_description' => null,
        'reading_time_minutes' => 1,
    ]);
}

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->admin = User::factory()->create();
    $this->admin->assignRole(config('admin.roles.superadmin'));

    $this->actingAs($this->admin, 'admin');
    Filament::setCurrentPanel('admin');
});

it('soft deletes a blog post from the admin table and keeps its cover media', function (): void {
    $post = createDeletableBlogPost($this->admin);
    $assetId = (int) $post->cover_image_media_id;

    Livewire::test(ListBlogPosts::class)
        ->callAction(TestAction::make('delete')->table($post));

    expect(BlogPost::query()->whereKey($post->getKey())->exists())->toBeFalse()
        ->and(BlogPost::withTrashed()->whereKey($post->getKey())->first()?->trashed())->toBeTrue()
        ->and(MediaAsset::query()->whereKey($assetId)->exists())->toBeTrue();
});

it('restores a soft deleted blog post from the admin table', function (): void {
    $post = createDeletableBlogPost($this->admin);
    $post->delete();

    Livewire::test(ListBlogPosts::class)
        ->filterTable('trashed', true)
        ->callAction(TestAction::make('restore')->table($post));

    expect(BlogPost::query()->whereKey($post->getKey())->exists())->toBeTrue();
});

it('blocks permanently deleting a category whose posts are only soft deleted', function (): void {
    $category = BlogCategory::query()->create([
        'public_id' => (string) Str::ulid(),
        'translation_key' => (string) Str::ulid(),
        'created_by_id' => $this->admin->getKey(),
        'locale' => 'uz',
        'title' => 'Yangiliklar',
        'slug' => 'yangiliklar-'.Str::lower((string) Str::ulid()),
    ]);

    $post = createDeletableBlogPost($this->admin);
    $post->forceFill(['category_id' => $category->getKey()])->save();
    $post->delete();

    $service = app(BlogManagementService::class);

    expect(fn () => $service->forceDeleteCategory($category))->toThrow(ValidationException::class);

    $service->deleteCategory($category);

    expect(BlogCategory::withTrashed()->whereKey($category->getKey())->first()?->trashed())->toBeTrue();
});

it('permanently deletes a blog post and its cover media only on the force delete path', function (): void {
    $post = createDeletableBlogPost($this->admin);
    $assetId = (int) $post->cover_image_media_id;
    $post->delete();

    app(BlogManagementService::class)->forceDeletePost($post);

    expect(BlogPost::withTrashed()->whereKey($post->getKey())->exists())->toBeFalse()
        ->and(MediaAsset::query()->whereKey($assetId)->exists())->toBeFalse();
});
