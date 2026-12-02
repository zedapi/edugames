<?php

use App\Filament\Resources\BlogPosts\Pages\EditBlogPost;
use App\Models\BlogPost;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;
use Livewire\Livewire;

uses(RefreshDatabase::class);

it('renders the admin blog post edit page for an existing record', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->admin()->create();
    $admin->assignRole(config('admin.roles.superadmin'));

    $post = BlogPost::query()->create([
        'public_id' => (string) Str::ulid(),
        'translation_key' => (string) Str::ulid(),
        'author_id' => $admin->getKey(),
        'category_id' => null,
        'locale' => 'uz',
        'title' => 'Tahrirlanadigan maqola',
        'slug' => 'tahrirlanadigan-maqola',
        'excerpt' => 'Qisqacha mazmun',
        'content' => '<p>Matn</p>',
        'cover_image_media_id' => null,
        'views_count' => 0,
        'is_featured' => false,
        'is_published' => true,
        'published_at' => now()->subHour(),
        'meta_title' => null,
        'meta_description' => null,
        'reading_time_minutes' => 1,
    ]);

    // Regression: the media-section closures type-hint `?BlogPost`, which resolved to the
    // form's own namespace while the model import was missing, so every edit page threw a
    // TypeError and returned 500.
    $this->actingAs($admin, 'admin')
        ->get('/admin/blog-posts/'.$post->getKey().'/edit')
        ->assertOk()
        ->assertSee('Tahrirlanadigan maqola', false);
});

it('keeps the published slug when the blog post title is renamed', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->admin()->create();
    $admin->assignRole(config('admin.roles.superadmin'));

    $post = BlogPost::query()->create([
        'public_id' => (string) Str::ulid(),
        'translation_key' => (string) Str::ulid(),
        'author_id' => $admin->getKey(),
        'category_id' => null,
        'locale' => 'uz',
        'title' => 'Eski sarlavha',
        'slug' => 'eski-sarlavha',
        'excerpt' => 'Qisqacha mazmun',
        'content' => '<p>Matn</p>',
        'cover_image_media_id' => null,
        'views_count' => 0,
        'is_featured' => false,
        'is_published' => true,
        'published_at' => now()->subHour(),
        'meta_title' => null,
        'meta_description' => null,
        'reading_time_minutes' => 1,
    ]);

    $this->actingAs($admin, 'admin');
    Filament::setCurrentPanel('admin');

    Livewire::test(EditBlogPost::class, ['record' => $post->getKey()])
        ->fillForm(['title' => 'Yangi sarlavha'])
        ->call('save')
        ->assertHasNoFormErrors();

    $fresh = $post->fresh();

    expect($fresh->title)->toBe('Yangi sarlavha')
        ->and($fresh->slug)->toBe('eski-sarlavha');
});
