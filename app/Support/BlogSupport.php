<?php

namespace App\Support;

class BlogSupport
{
    public static function isReady(): bool
    {
        return DatabaseReadiness::tables([
            'blog_categories',
            'blog_posts',
            'blog_post_views',
            'blog_post_reactions',
        ], 'blog');
    }
}
