<?php

use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function seedLegacyBlogView(?string $sessionId): int
{
    $postId = DB::table('blog_posts')->insertGetId([
        'public_id' => (string) Str::ulid(),
        'author_id' => User::factory()->create()->getKey(),
        'locale' => 'uz',
        'title' => 'Legacy view post',
        'slug' => 'legacy-view-post-'.uniqid(),
        'content' => '<p>x</p>',
        'is_published' => 1,
        'published_at' => now(),
        'created_at' => now(),
        'updated_at' => now(),
    ]);

    return DB::table('blog_post_views')->insertGetId([
        'blog_post_id' => $postId,
        'session_id' => $sessionId,
        'viewed_at' => now(),
    ]);
}

function blogViewSession(int $id): ?string
{
    return DB::table('blog_post_views')->where('id', $id)->value('session_id');
}

it('reports without writing until --apply is passed', function (): void {
    $raw = 'A1b2C3d4E5f6G7h8I9j0KlMnOpQrStUv';
    $id = seedLegacyBlogView($raw);

    $this->artisan('blog:hash-view-sessions')->assertSuccessful();

    expect(blogViewSession($id))->toBe($raw);
});

it('replaces a legacy raw session identifier with its digest', function (): void {
    $raw = 'A1b2C3d4E5f6G7h8I9j0KlMnOpQrStUv';
    $id = seedLegacyBlogView($raw);

    $this->artisan('blog:hash-view-sessions', ['--apply' => true, '--pause-ms' => 0])->assertSuccessful();

    expect(blogViewSession($id))->toBe(hash('sha256', $raw));
});

it('leaves an already hashed value and a null value untouched across re-runs', function (): void {
    $digest = hash('sha256', 'already-hashed');
    $hashedId = seedLegacyBlogView($digest);
    $nullId = seedLegacyBlogView(null);

    $this->artisan('blog:hash-view-sessions', ['--apply' => true, '--pause-ms' => 0])->assertSuccessful();
    $this->artisan('blog:hash-view-sessions', ['--apply' => true, '--pause-ms' => 0])->assertSuccessful();

    expect(blogViewSession($hashedId))->toBe($digest)
        ->and(blogViewSession($nullId))->toBeNull();
});
