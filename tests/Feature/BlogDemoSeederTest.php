<?php

use App\Models\BlogCategory;
use App\Models\BlogPost;
use Database\Seeders\BlogDemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

it('seeds localized education and ai demo blog posts idempotently', function (): void {
    $this->seed(BlogDemoSeeder::class);

    $publicIds = [
        'categories' => BlogCategory::query()
            ->where('translation_key', 'demo-education-ai-news')
            ->orderBy('locale')
            ->pluck('public_id', 'locale')
            ->all(),
        'posts' => BlogPost::query()
            ->where('translation_key', 'like', 'demo-%')
            ->orderBy('translation_key')
            ->orderBy('locale')
            ->get(['locale', 'translation_key', 'public_id'])
            ->mapWithKeys(fn (BlogPost $post): array => [$post->translation_key.':'.$post->locale => $post->public_id])
            ->all(),
    ];

    $this->seed(BlogDemoSeeder::class);

    $locales = ['uz', 'en', 'ru', 'de', 'es'];

    foreach ($locales as $locale) {
        expect(BlogCategory::query()
            ->where('translation_key', 'demo-education-ai-news')
            ->where('locale', $locale)
            ->where('is_active', true)
            ->count())->toBe(1);

        $posts = BlogPost::query()
            ->where('locale', $locale)
            ->where('is_published', true)
            ->whereNotNull('published_at')
            ->where('translation_key', 'like', 'demo-%')
            ->get();

        expect($posts)->toHaveCount(4);
        expect($posts->whereNotNull('cover_image_media_id'))->toHaveCount(2);
        expect($posts->whereNull('cover_image_media_id'))->toHaveCount(2);
    }

    expect(BlogPost::query()->where('translation_key', 'like', 'demo-%')->count())->toBe(20);
    expect(BlogCategory::query()
        ->where('translation_key', 'demo-education-ai-news')
        ->orderBy('locale')
        ->pluck('public_id', 'locale')
        ->all())->toBe($publicIds['categories']);
    expect(BlogPost::query()
        ->where('translation_key', 'like', 'demo-%')
        ->orderBy('translation_key')
        ->orderBy('locale')
        ->get(['locale', 'translation_key', 'public_id'])
        ->mapWithKeys(fn (BlogPost $post): array => [$post->translation_key.':'.$post->locale => $post->public_id])
        ->all())->toBe($publicIds['posts']);
    expect(BlogPost::query()
        ->where('translation_key', 'like', 'demo-%')
        ->pluck('translation_key')
        ->push('demo-education-ai-news')
        ->every(fn (string $key): bool => strlen($key) <= 26))->toBeTrue();
});
