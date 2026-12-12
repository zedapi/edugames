<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * One reaction per account per post. The unique key is the de-duplication
 * mechanism, as `library_book_events` already does it, never a read-then-write
 * window. The two counters on `blog_posts` are written with the query builder
 * so `updated_at` never moves: it is the sitemap's `lastmod` and the post's
 * `article_modified_time`.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('blog_posts')) {
            return;
        }

        if (! Schema::hasTable('blog_post_reactions')) {
            Schema::create('blog_post_reactions', function (Blueprint $table): void {
                $table->id();
                $table->foreignId('blog_post_id')->constrained('blog_posts')->cascadeOnDelete();
                $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
                $table->tinyInteger('value');
                $table->timestamps();

                $table->unique(['blog_post_id', 'user_id'], 'blog_post_reactions_post_user_unique');
                $table->index(['user_id', 'blog_post_id'], 'blog_post_reactions_user_idx');
            });
        }

        Schema::table('blog_posts', function (Blueprint $table): void {
            if (! Schema::hasColumn('blog_posts', 'likes_count')) {
                $table->unsignedBigInteger('likes_count')->default(0)->after('views_count');
            }

            if (! Schema::hasColumn('blog_posts', 'dislikes_count')) {
                $table->unsignedBigInteger('dislikes_count')->default(0)->after('likes_count');
            }
        });
    }

    public function down(): void
    {
        throw new RuntimeException('This migration is forward-only.');
    }
};
