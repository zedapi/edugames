<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\BlogPost;
use App\Models\BlogPostReaction;
use App\Support\ApiResponse;
use App\Support\BlogSupport;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class BlogReactionController extends Controller
{
    public function store(Request $request, BlogPost $post): JsonResponse
    {
        abort_unless(BlogSupport::isReady(), 404);

        $viewer = $request->user();

        if ($viewer === null) {
            return ApiResponse::error('blog_forbidden', 'blog.reaction.sign_in', 403);
        }

        $published = BlogPost::query()->published()->whereKey($post->getKey())->exists();

        if (! $published) {
            abort(404);
        }

        $validated = $request->validate([
            'value' => ['required', 'integer', Rule::in([BlogPostReaction::LIKE, BlogPostReaction::DISLIKE])],
        ]);

        $value = (int) $validated['value'];

        [$likes, $dislikes, $mine] = DB::transaction(function () use ($post, $viewer, $value): array {
            $existing = BlogPostReaction::query()
                ->where('blog_post_id', $post->getKey())
                ->where('user_id', $viewer->getKey())
                ->lockForUpdate()
                ->first();

            if ($existing !== null && $existing->value === $value) {
                $existing->delete();
                $mine = null;
            } elseif ($existing !== null) {
                $existing->update(['value' => $value]);
                $mine = $value;
            } else {
                BlogPostReaction::query()->create([
                    'blog_post_id' => $post->getKey(),
                    'user_id' => $viewer->getKey(),
                    'value' => $value,
                ]);
                $mine = $value;
            }

            $likes = BlogPostReaction::query()
                ->where('blog_post_id', $post->getKey())
                ->where('value', BlogPostReaction::LIKE)
                ->count();

            $dislikes = BlogPostReaction::query()
                ->where('blog_post_id', $post->getKey())
                ->where('value', BlogPostReaction::DISLIKE)
                ->count();

            // The raw builder, so `updated_at` stays where it is: it is the
            // sitemap's `lastmod` and the post's `article_modified_time`.
            DB::table('blog_posts')
                ->where('id', $post->getKey())
                ->update(['likes_count' => $likes, 'dislikes_count' => $dislikes]);

            return [$likes, $dislikes, $mine];
        });

        return ApiResponse::success('blog_reaction_saved', 'blog.reaction.saved', [
            'likes' => $likes,
            'dislikes' => $dislikes,
            'mine' => $mine,
        ]);
    }
}
