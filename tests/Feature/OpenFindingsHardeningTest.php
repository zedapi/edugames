<?php

use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Auth\AuthRateLimiterService;
use App\Services\Blog\BlogManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Session\Middleware\StartSession;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Route;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function hardeningImageAsset(User $owner): MediaAsset
{
    return MediaAsset::query()->create([
        'uuid' => (string) Str::uuid(),
        'user_id' => $owner->getKey(),
        'disk' => 'public',
        'path' => 'blog/blog-category/'.Str::random(8).'.webp',
        'original_name' => 'cover.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 10,
    ]);
}

it('clears a blog category image only when the removal flag is set', function (): void {
    $actor = User::factory()->admin()->create();
    $asset = hardeningImageAsset($actor);

    $category = BlogCategory::query()->create([
        'public_id' => (string) Str::ulid(),
        'translation_key' => (string) Str::ulid(),
        'created_by_id' => $actor->getKey(),
        'locale' => 'uz',
        'title' => 'Kategoriya',
        'slug' => 'kategoriya-'.Str::random(5),
        'image_media_id' => $asset->getKey(),
        'sort_order' => 0,
        'is_active' => true,
    ]);

    app(BlogManagementService::class)->updateCategory($category, $actor, [
        'locale' => 'uz',
        'title' => 'Kategoriya',
        'slug' => $category->slug,
        'image' => null,
        'remove_image' => '1',
        'sort_order' => 0,
        'is_active' => true,
    ]);

    expect($category->fresh()->image_media_id)->toBeNull();
});

it('keeps the blog category image on an ordinary edit that uploads no file', function (): void {
    $actor = User::factory()->admin()->create();
    $asset = hardeningImageAsset($actor);

    $category = BlogCategory::query()->create([
        'public_id' => (string) Str::ulid(),
        'translation_key' => (string) Str::ulid(),
        'created_by_id' => $actor->getKey(),
        'locale' => 'uz',
        'title' => 'Kategoriya',
        'slug' => 'kategoriya-'.Str::random(5),
        'image_media_id' => $asset->getKey(),
        'sort_order' => 0,
        'is_active' => true,
    ]);

    app(BlogManagementService::class)->updateCategory($category, $actor, [
        'locale' => 'uz',
        'title' => 'Yangi nom',
        'slug' => $category->slug,
        'image' => null,
        'sort_order' => 0,
        'is_active' => true,
    ]);

    expect($category->fresh()->image_media_id)->toBe($asset->getKey());
});

it('clears a blog post cover only when the removal flag is set', function (): void {
    $actor = User::factory()->admin()->create();
    $asset = hardeningImageAsset($actor);

    $post = BlogPost::query()->create([
        'public_id' => (string) Str::ulid(),
        'author_id' => $actor->getKey(),
        'locale' => 'uz',
        'title' => 'Post',
        'slug' => 'post-'.Str::random(5),
        'excerpt' => 'Qisqacha',
        'content' => '<p>Matn</p>',
        'cover_image_media_id' => $asset->getKey(),
        'is_published' => false,
    ]);

    app(BlogManagementService::class)->updatePost($post, $actor, [
        'locale' => 'uz',
        'title' => 'Post',
        'slug' => $post->slug,
        'excerpt' => 'Qisqacha',
        'content' => '<p>Matn</p>',
        'cover_image' => null,
        'remove_cover_image' => '1',
        'is_published' => false,
    ]);

    expect($post->fresh()->cover_image_media_id)->toBeNull();
});

it('blocks a login spray against one account regardless of the source address', function (): void {
    $owner = User::factory()->create(['username' => 'sprayed_owner']);
    app(AuthRateLimiterService::class)->clearLogin(request(), $owner, 'sprayed_owner');

    for ($attempt = 0; $attempt < 20; $attempt++) {
        $this->withServerVariables(['REMOTE_ADDR' => '203.0.113.'.($attempt + 1)])
            ->post('/uz/login', [
                'username' => 'sprayed_owner',
                'password' => 'wrong-password-'.$attempt,
            ]);
    }

    expect(app(AuthRateLimiterService::class)->accountIsLockedOut('sprayed_owner'))->toBeTrue();
});

it('counts only failed credential checks against the account budget', function (): void {
    $owner = User::factory()->create([
        'username' => 'careful_owner',
        'password' => Hash::make('CorrectPass!2026'),
    ]);
    app(AuthRateLimiterService::class)->clearLogin(request(), $owner, 'careful_owner');

    // A third party cannot burn the budget with correct-password requests, and a
    // successful sign-in clears whatever they did accumulate.
    for ($attempt = 0; $attempt < 30; $attempt++) {
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.'.($attempt + 1)])
            ->post('/uz/login', [
                'username' => 'careful_owner',
                'password' => 'CorrectPass!2026',
            ]);
    }

    expect(app(AuthRateLimiterService::class)->accountIsLockedOut('careful_owner'))->toBeFalse();
});
it('keeps the internal realtime endpoints out of the session stack', function (): void {
    foreach (['games.online.internal.catalog', 'games.online.internal.content-set', 'live.internal.desired', 'live.internal.output', 'live.internal.report'] as $name) {
        $route = Route::getRoutes()->getByName($name);

        $middleware = collect($route->gatherMiddleware())
            ->flatMap(fn (string $entry): array => Route::getMiddlewareGroups()[$entry] ?? [$entry])
            ->reject(fn (string $entry): bool => in_array($entry, $route->excludedMiddleware(), true))
            ->all();

        expect($route)->not->toBeNull("Route [{$name}] is not registered.")
            ->and($middleware)->not->toContain(StartSession::class);
    }
});

it('keeps the online quiz destructive routes behind the games.create throttle', function (): void {
    foreach ([
        'games.online-quiz.questions.destroy',
        'games.online-quiz.subjects.visibility.update',
        'games.online-quiz.subjects.destroy',
    ] as $name) {
        $route = Route::getRoutes()->getByName($name);

        expect($route)->not->toBeNull("Route [{$name}] is not registered.")
            ->and($route?->gatherMiddleware())->toContain('throttle:games.create');
    }
});

it('keeps a blog post cover on an ordinary edit that uploads no file', function (): void {
    $actor = User::factory()->admin()->create();
    $asset = hardeningImageAsset($actor);

    $post = BlogPost::query()->create([
        'public_id' => (string) Str::ulid(),
        'author_id' => $actor->getKey(),
        'locale' => 'uz',
        'title' => 'Post',
        'slug' => 'post-'.Str::random(5),
        'excerpt' => 'Qisqacha',
        'content' => '<p>Matn</p>',
        'cover_image_media_id' => $asset->getKey(),
        'is_published' => false,
    ]);

    // An untouched file input still posts the key with a null value, so "key present"
    // must not read as "cleared": that shape destroyed the image and its stored file.
    app(BlogManagementService::class)->updatePost($post, $actor, [
        'locale' => 'uz',
        'title' => 'Tuzatilgan sarlavha',
        'slug' => $post->slug,
        'excerpt' => 'Qisqacha',
        'content' => '<p>Matn</p>',
        'cover_image' => null,
        'is_published' => false,
    ]);

    expect($post->fresh()->cover_image_media_id)->toBe($asset->getKey())
        ->and(MediaAsset::query()->whereKey($asset->getKey())->exists())->toBeTrue();
});

// The presence assertion above pins the wiring; this one proves the limiter
// actually answers 429 on the route once the shared budget is spent.
it('throttles a burst of online quiz question deletes with a real 429', function (): void {
    $user = User::factory()->create();

    foreach (range(1, 8) as $attempt) {
        $this->actingAs($user)
            ->delete('/uz/games/online-quiz/subjects/1/questions/1')
            ->assertNotFound();
    }

    // The shared limiter answers a browser form with a redirect-plus-error and
    // a JSON caller with the bare 429; the JSON shape is the unambiguous pin.
    $this->actingAs($user)
        ->deleteJson('/uz/games/online-quiz/subjects/1/questions/1')
        ->assertStatus(429);
});
