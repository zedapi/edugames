<?php

use App\Models\BlogCategory;
use App\Models\MediaAsset;
use App\Models\User;
use Database\Seeders\RolesAndPermissionsSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('renders the filament admin login page', function () {
    $this->get('/admin/login')->assertOk();
});

it('forbids authenticated users without admin access from the admin panel', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $user = User::factory()->create();

    $this->actingAs($user, 'admin')
        ->get('/admin')
        ->assertForbidden();
});

it('allows admin users into the filament panel', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->admin()->create();

    $this->followingRedirects()
        ->actingAs($admin, 'admin')
        ->get('/admin')
        ->assertOk();
});

it('renders filament blog images with the current request host', function () {
    $this->seed(RolesAndPermissionsSeeder::class);

    $admin = User::factory()->admin()->create();

    $asset = MediaAsset::query()->create([
        'user_id' => $admin->getKey(),
        'disk' => 'public',
        'path' => 'blog/blog-category/test-category.jpg',
        'original_name' => 'test-category.jpg',
        'mime_type' => 'image/jpeg',
        'size_bytes' => 10,
        'kind' => 'blog-category',
    ]);

    BlogCategory::query()->create([
        'public_id' => (string) Str::ulid(),
        'created_by_id' => $admin->getKey(),
        'locale' => 'uz',
        'title' => 'Yangiliklar',
        'slug' => 'yangiliklar',
        'description' => null,
        'image_media_id' => $asset->getKey(),
        'sort_order' => 10,
        'is_active' => true,
    ]);

    $this->withServerVariables(['HTTP_HOST' => '127.0.0.1:8000'])
        ->actingAs($admin, 'admin')
        ->get('http://127.0.0.1:8000/admin/blog-categories')
        ->assertOk()
        ->assertSee('http://127.0.0.1:8000/storage/blog/blog-category/test-category.jpg', false)
        ->assertDontSee('http://localhost/storage/blog/blog-category/test-category.jpg', false);
});

it('sends one policy whose nonce the refusal page carries', function (): void {
    $this->seed(RolesAndPermissionsSeeder::class);

    $response = $this->actingAs(User::factory()->create(), 'admin')->get('/admin');

    $response->assertForbidden();
    $policies = $response->headers->all('Content-Security-Policy');

    expect($policies)->toHaveCount(1);
    preg_match("/'nonce-([^']+)'/", $policies[0], $announced);
    preg_match_all('/ nonce="([^"]*)"/', (string) $response->getContent(), $rendered);

    expect(array_values(array_unique($rendered[1])))->toBe([$announced[1]]);
});
