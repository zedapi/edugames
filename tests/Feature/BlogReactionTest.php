<?php

use App\Models\BlogPost;
use App\Models\BlogPostReaction;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function reactionPost(): BlogPost
{
    return BlogPost::query()->create([
        'public_id' => (string) Str::ulid(),
        'translation_key' => (string) Str::ulid(),
        'author_id' => User::factory()->create()->getKey(),
        'category_id' => null,
        'locale' => 'uz',
        'title' => 'Reaksiya posti',
        'slug' => 'reaksiya-posti',
        'excerpt' => 'Qisqacha',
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
}

function react(User $user, BlogPost $post, int $value)
{
    return test()->actingAs($user)->postJson(
        '/api/v1/blog/'.$post->getKey().'/reaction',
        ['value' => $value],
        browserApiHeaders(),
    );
}

// One account holds one reaction per post, and the unique index is the
// mechanism — not a read-then-write window — so a repeat is proven by sending
// one rather than by reading the schema.
it('removes the reaction when the same one is sent twice', function (): void {
    $user = User::factory()->create();
    $post = reactionPost();

    react($user, $post, BlogPostReaction::LIKE)
        ->assertOk()
        ->assertJsonPath('data.likes', 1)
        ->assertJsonPath('data.mine', 1);

    react($user, $post, BlogPostReaction::LIKE)
        ->assertOk()
        ->assertJsonPath('data.likes', 0)
        ->assertJsonPath('data.mine', null);

    expect(BlogPostReaction::query()->count())->toBe(0)
        ->and($post->fresh()->likes_count)->toBe(0);
});

it('switches a like to a dislike in one request', function (): void {
    $user = User::factory()->create();
    $post = reactionPost();

    react($user, $post, BlogPostReaction::LIKE)->assertOk();
    react($user, $post, BlogPostReaction::DISLIKE)
        ->assertOk()
        ->assertJsonPath('data.likes', 0)
        ->assertJsonPath('data.dislikes', 1)
        ->assertJsonPath('data.mine', -1);

    expect(BlogPostReaction::query()->count())->toBe(1)
        ->and($post->fresh()->likes_count)->toBe(0)
        ->and($post->fresh()->dislikes_count)->toBe(1);
});

it('writes no row for a guest', function (): void {
    $post = reactionPost();

    $this->postJson(
        '/api/v1/blog/'.$post->getKey().'/reaction',
        ['value' => BlogPostReaction::LIKE],
        browserApiHeaders(),
    )->assertStatus(401);

    expect(BlogPostReaction::query()->count())->toBe(0);
});

it('refuses a value outside like and dislike', function (): void {
    $user = User::factory()->create();
    $post = reactionPost();

    react($user, $post, 5)->assertStatus(422);

    expect(BlogPostReaction::query()->count())->toBe(0);
});

// The counters ride on blog_posts, which the sitemap reads as lastmod and the
// post page emits as article_modified_time, so a reaction must not move
// updated_at.
it('leaves the post timestamp where it is', function (): void {
    $user = User::factory()->create();
    $post = reactionPost();

    DB::table('blog_posts')->where('id', $post->getKey())->update(['updated_at' => now()->subYear()]);
    $before = (string) DB::table('blog_posts')->where('id', $post->getKey())->value('updated_at');

    react($user, $post, BlogPostReaction::LIKE)->assertOk();

    expect((string) DB::table('blog_posts')->where('id', $post->getKey())->value('updated_at'))->toBe($before);
});

it('shows a guest the counts and a sign-in link instead of the controls', function (): void {
    $post = reactionPost();
    DB::table('blog_posts')->where('id', $post->getKey())->update(['likes_count' => 3]);

    $html = (string) $this->get('/uz/blog/'.$post->slug)->assertOk()->getContent();

    expect($html)->toContain(__('blog.reaction.sign_in'))
        ->and($html)->not->toContain('blogReaction(')
        ->and($html)->toContain(number_format(3));
});
