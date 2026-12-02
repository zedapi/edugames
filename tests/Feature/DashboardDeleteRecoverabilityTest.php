<?php

use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\User;
use App\Models\VideoLesson;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->author = User::factory()->create();
    $this->author->givePermissionTo(config('admin.permissions.content_manage'));

    $this->actingAs($this->author);
});

it('soft deletes a blog post from the dashboard so the admin trash view can restore it', function (): void {
    $post = BlogPost::query()->create([
        'public_id' => (string) Str::ulid(),
        'translation_key' => (string) Str::ulid(),
        'author_id' => $this->author->getKey(),
        'locale' => 'uz',
        'title' => 'Dashboard maqolasi',
        'slug' => 'dashboard-maqolasi-'.Str::lower((string) Str::ulid()),
        'excerpt' => 'Qisqacha',
        'content' => '<p>Matn</p>',
        'views_count' => 0,
        'is_featured' => false,
        'is_published' => true,
        'published_at' => now()->subHour(),
        'reading_time_minutes' => 1,
    ]);

    $this->delete(route('blog.manage.destroy', ['locale' => 'uz', 'post' => $post]))
        ->assertRedirect();

    expect(BlogPost::query()->whereKey($post->getKey())->exists())->toBeFalse()
        ->and(BlogPost::withTrashed()->whereKey($post->getKey())->first()?->trashed())->toBeTrue();
});

it('soft deletes a blog category from the dashboard so the admin trash view can restore it', function (): void {
    $category = BlogCategory::query()->create([
        'public_id' => (string) Str::ulid(),
        'translation_key' => (string) Str::ulid(),
        'created_by_id' => $this->author->getKey(),
        'locale' => 'uz',
        'title' => 'Dashboard turkumi',
        'slug' => 'dashboard-turkumi-'.Str::lower((string) Str::ulid()),
    ]);

    $this->delete(route('blog.manage.categories.destroy', ['locale' => 'uz', 'category' => $category]))
        ->assertRedirect();

    expect(BlogCategory::query()->whereKey($category->getKey())->exists())->toBeFalse()
        ->and(BlogCategory::withTrashed()->whereKey($category->getKey())->first()?->trashed())->toBeTrue();
});

it('soft deletes a video lesson from the dashboard so the admin trash view can restore it', function (): void {
    $lesson = VideoLesson::query()->create([
        'public_id' => (string) Str::ulid(),
        'translation_key' => (string) Str::ulid(),
        'creator_id' => $this->author->getKey(),
        'locale' => 'uz',
        'title' => 'Dashboard darsi',
        'slug' => 'dashboard-darsi-'.Str::lower((string) Str::ulid()),
        'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'youtube_id' => 'dQw4w9WgXcQ',
        'sort_order' => 0,
        'is_published' => true,
        'published_at' => now()->subHour(),
    ]);

    $this->delete(route('videos.manage.destroy', ['locale' => 'uz', 'lesson' => $lesson]))
        ->assertRedirect();

    expect(VideoLesson::query()->whereKey($lesson->getKey())->exists())->toBeFalse()
        ->and(VideoLesson::withTrashed()->whereKey($lesson->getKey())->first()?->trashed())->toBeTrue();
});
