<?php

use App\Models\User;
use App\Models\VideoLesson;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

it('points each hreflang at the sibling lesson and emits none where no lesson exists', function (): void {
    $creator = User::factory()->create();
    $translationKey = (string) Str::ulid();

    $lesson = fn (string $locale, string $slug): VideoLesson => VideoLesson::query()->create([
        'public_id' => (string) Str::ulid(),
        'translation_key' => $translationKey,
        'creator_id' => $creator->getKey(),
        'locale' => $locale,
        'title' => 'Lesson '.$locale,
        'slug' => $slug,
        'description' => 'Lesson '.$locale,
        'youtube_url' => 'https://www.youtube.com/watch?v=dQw4w9WgXcQ',
        'youtube_id' => 'dQw4w9WgXcQ',
        'sort_order' => 1,
        'is_published' => true,
        'published_at' => now()->subMinute(),
    ]);

    $lesson('uz', 'arqon-tortish');
    $lesson('en', 'tug-of-war');

    $this->get('/uz/videos/arqon-tortish')
        ->assertOk()
        ->assertSee('hreflang="uz" href="http://localhost/uz/videos/arqon-tortish"', false)
        ->assertSee('hreflang="en" href="http://localhost/en/videos/tug-of-war"', false)
        // SEO-03: no Russian translation, so no Russian alternate — an index never links back.
        ->assertDontSee('hreflang="ru"', false)
        ->assertSee('hreflang="x-default" href="http://localhost/uz/videos/arqon-tortish"', false)
        ->assertDontSee('/en/videos/arqon-tortish', false);
});
