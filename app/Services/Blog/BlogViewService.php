<?php

namespace App\Services\Blog;

use App\Models\BlogPost;
use App\Models\BlogPostView;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class BlogViewService
{
    private const COOLDOWN_MINUTES = 30;

    public function record(BlogPost $post, Request $request): void
    {
        $sessionKey = 'blog.posts.viewed.'.$post->getKey();
        $lastViewedAt = (int) $request->session()->get($sessionKey, 0);

        if ($lastViewedAt > 0 && now()->diffInMinutes(\Carbon\Carbon::createFromTimestamp($lastViewedAt), true) < self::COOLDOWN_MINUTES) {
            return;
        }

        DB::transaction(function () use ($post, $request, $sessionKey) {
            BlogPostView::query()->create([
                'blog_post_id' => $post->getKey(),
                // Never the raw identifier: a live session id in an analytics table is
                // hijack input the moment that table leaks, and nothing reads it back.
                'session_id' => $this->hashValue($request->session()->getId()),
                'ip_hash' => $this->hashValue($request->ip()),
                'user_agent_hash' => $this->hashValue($request->userAgent()),
                'viewed_at' => now(),
            ]);

            BlogPost::query()
                ->whereKey($post->getKey())
                ->increment('views_count');

            $request->session()->put($sessionKey, now()->timestamp);
        });
    }

    private function hashValue(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' ? hash('sha256', $value) : null;
    }
}
