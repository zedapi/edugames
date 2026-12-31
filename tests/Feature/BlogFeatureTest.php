<?php

use App\Filament\Resources\BlogCategories\BlogCategoryResource;
use App\Filament\Resources\BlogPosts\BlogPostResource;
use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\BlogPostView;
use App\Models\MediaAsset;
use App\Models\User;
use App\Support\Localization;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

uses(RefreshDatabase::class);

function blogGameKey(string $path): string
{
    return (string) array_search($path, config('edugames.blog.game_links'), true);
}

it('shows only published posts for the active locale and category', function () {
    $author = User::factory()->create();
    $uzCategory = createBlogCategory($author, [
        'locale' => 'uz',
        'title' => 'Yangiliklar',
        'slug' => 'yangiliklar',
    ]);
    $otherCategory = createBlogCategory($author, [
        'locale' => 'uz',
        'title' => 'Qo`llanmalar',
        'slug' => 'qollanmalar',
    ]);

    $visiblePost = createBlogPost($author, [
        'category_id' => $uzCategory->getKey(),
        'locale' => 'uz',
        'title' => 'Ko`rinadigan maqola',
        'slug' => 'korinadigan-maqola',
        'published_at' => now()->subHour(),
    ]);
    $otherCategoryPost = createBlogPost($author, [
        'category_id' => $otherCategory->getKey(),
        'locale' => 'uz',
        'title' => 'Boshqa kategoriya post',
        'slug' => 'boshqa-kategoriya-post',
        'published_at' => now()->subMinutes(30),
    ]);
    createBlogPost($author, [
        'category_id' => $uzCategory->getKey(),
        'locale' => 'uz',
        'title' => 'Qoralama post',
        'slug' => 'qoralama-post',
        'is_published' => false,
        'published_at' => null,
    ]);
    createBlogPost($author, [
        'locale' => 'ru',
        'title' => 'Russkiy post',
        'slug' => 'russkiy-post',
        'published_at' => now()->subHour(),
    ]);

    $this->get('/uz/blog')
        ->assertOk()
        ->assertSee($visiblePost->title)
        ->assertSee($otherCategoryPost->title)
        ->assertSee("0 ko'rish")
        ->assertDontSee("ko'rishlar")
        ->assertDontSee('Pagination Navigation')
        ->assertDontSee('Qoralama post')
        ->assertDontSee('Russkiy post');

    $this->get('/uz/blog/category/'.$uzCategory->slug)
        ->assertOk()
        ->assertSee($visiblePost->title)
        ->assertDontSee($otherCategoryPost->title);
});

it('uses the translated blog category slug when switching locales', function () {
    $author = User::factory()->create();
    $translationKey = (string) Str::ulid();

    createBlogCategory($author, [
        'translation_key' => $translationKey,
        'locale' => 'uz',
        'title' => 'Yangiliklar',
        'slug' => 'yangiliklar',
        'sort_order' => 10,
    ]);

    createBlogCategory($author, [
        'translation_key' => $translationKey,
        'locale' => 'ru',
        'title' => 'Novosti',
        'slug' => 'novosti',
        'sort_order' => 10,
    ]);

    $this->get('/ru/blog/category/novosti?sort=latest')
        ->assertOk()
        ->assertSee('/uz/blog/category/yangiliklar?sort=latest', false)
        ->assertSee('hreflang="uz" href="http://localhost/uz/blog/category/yangiliklar"', false)
        ->assertDontSee('/uz/blog/category/novosti?sort=latest', false);
});

it('falls back to the blog index when a target category translation is missing', function () {
    $author = User::factory()->create();

    createBlogCategory($author, [
        'translation_key' => (string) Str::ulid(),
        'locale' => 'ru',
        'title' => 'Novosti',
        'slug' => 'novosti',
        'sort_order' => 10,
    ]);

    createBlogCategory($author, [
        'translation_key' => (string) Str::ulid(),
        'locale' => 'uz',
        'title' => 'Boshqa kategoriya',
        'slug' => 'boshqa-kategoriya',
        'sort_order' => 10,
    ]);

    $this->get('/ru/blog/category/novosti?sort=popular')
        ->assertOk()
        ->assertSee('/uz/blog?sort=popular', false)
        ->assertDontSee('/uz/blog/category/boshqa-kategoriya?sort=popular', false)
        ->assertDontSee('/uz/blog/category/novosti?sort=popular', false);
});

it('uses the translated blog post slug when switching locales', function () {
    $author = User::factory()->create();
    $translationKey = (string) Str::ulid();

    createBlogPost($author, [
        'translation_key' => $translationKey,
        'locale' => 'uz',
        'title' => 'Platforma yangiliklari',
        'slug' => 'platforma-yangiliklari',
        'published_at' => now()->subHour(),
    ]);

    createBlogPost($author, [
        'translation_key' => $translationKey,
        'locale' => 'ru',
        'title' => 'Novosti platformy',
        'slug' => 'novosti-platformy',
        'published_at' => now()->subHour(),
    ]);

    $this->get('/ru/blog/novosti-platformy')
        ->assertOk()
        ->assertSee('/uz/blog/platforma-yangiliklari', false)
        ->assertDontSee('/uz/blog/novosti-platformy', false);
});

it('increments a blog post view only once during the session cooldown window', function () {
    $author = User::factory()->create();
    $post = createBlogPost($author, [
        'locale' => 'uz',
        'title' => 'View test post',
        'slug' => 'view-test-post',
        'published_at' => now()->subMinutes(10),
    ]);

    $this->get('/uz/blog/'.$post->slug)->assertOk();
    $this->get('/uz/blog/'.$post->slug)->assertOk();

    expect($post->fresh()->views_count)->toBe(1);
    expect(BlogPostView::query()->where('blog_post_id', $post->getKey())->count())->toBe(1);
});

it('never stores a raw session identifier on a blog post view', function () {
    $author = User::factory()->create();
    $post = createBlogPost($author, [
        'locale' => 'uz',
        'title' => 'Session hash post',
        'slug' => 'session-hash-post',
        'published_at' => now()->subMinutes(10),
    ]);

    $this->get('/uz/blog/'.$post->slug)->assertOk();

    $view = BlogPostView::query()->where('blog_post_id', $post->getKey())->firstOrFail();

    expect($view->session_id)->toMatch('/^[a-f0-9]{64}$/');
    expect($view->session_id)->not->toBe(session()->getId());
    expect($view->session_id)->toBe(hash('sha256', session()->getId()));
});

it('normalizes mojibake blog content and keeps blog navigation active on post pages', function () {
    $author = User::factory()->create();
    $post = createBlogPost($author, [
        'locale' => 'uz',
        'title' => 'Prezident ayrim hokimlar',
        'slug' => 'prezident-ayrim-hokimlar',
        'content' => '<p>Prezident ayrim hokimlarning lavozimga loyiqligini koârib chiqishni topshirdi. ð @xushnudbek</p>',
        'published_at' => now()->subMinute(),
    ]);

    $this->get('/uz/blog/'.$post->slug)
        ->assertOk()
        ->assertSee('href="/uz/blog"', false)
        ->assertSee('aria-current="page"', false)
        ->assertSee('ko’rib chiqishni', false)
        ->assertSee('👉 @xushnudbek', false)
        ->assertDontSee('â', false)
        ->assertDontSee('ð', false);
});

it('forbids blog management routes for non admin users', function () {
    $user = User::factory()->create();

    $this->actingAs($user)
        ->get('/uz/dashboard/blog')
        ->assertForbidden();
});

it('allows admins to create blog categories and published posts', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->post('/uz/dashboard/blog/categories', [
            'locale' => 'uz',
            'title' => 'Announcements',
            'slug' => 'announcements',
            'description' => 'Category description',
            'sort_order' => 1,
            'is_active' => '1',
        ])
        ->assertRedirect('/uz/dashboard/blog/categories');

    $category = BlogCategory::query()->where('slug', 'announcements')->firstOrFail();

    $this->actingAs($admin)
        ->post('/uz/dashboard/blog', [
            'locale' => 'uz',
            'category_id' => $category->getKey(),
            'title' => 'First blog post',
            'slug' => 'first-blog-post',
            'content' => '<script>alert(1)</script><p>Hello blog world</p>',
            'is_published' => '1',
            'is_featured' => '1',
        ])
        ->assertRedirect('/uz/dashboard/blog');

    $post = BlogPost::query()->where('slug', 'first-blog-post')->firstOrFail();

    expect($post->is_published)->toBeTrue();
    expect($post->is_featured)->toBeTrue();
    expect($post->published_at)->not->toBeNull();
    expect($post->content)->not->toContain('<script');
    expect($post->content)->toContain('Hello blog world');
    expect($post->excerpt)->not->toBe('');

    $this->get($post->publicUrl())
        ->assertOk()
        ->assertSee('First blog post')
        ->assertSee('Hello blog world');
});

it('generates blog slug and seo fields when they are left blank', function () {
    $admin = User::factory()->admin()->create();

    $this->actingAs($admin)
        ->post('/uz/dashboard/blog', [
            'locale' => 'uz',
            'title' => 'SEO uchun maqola',
            'slug' => '',
            'content' => '<p>SEO tavsif uchun asosiy blog kontenti.</p>',
            'is_published' => '1',
        ])
        ->assertRedirect('/uz/dashboard/blog');

    $post = BlogPost::query()->where('slug', 'seo-uchun-maqola')->firstOrFail();

    expect($post->meta_title)->toBe('SEO uchun maqola')
        ->and($post->meta_description)->toBe('SEO tavsif uchun asosiy blog kontenti.');
});

it('keeps generated blog slugs unique against soft deleted records', function () {
    $author = User::factory()->create();

    $category = createBlogCategory($author, [
        'locale' => 'uz',
        'title' => 'Yangiliklar',
        'slug' => 'yangiliklar',
    ]);
    $category->delete();

    $post = createBlogPost($author, [
        'locale' => 'uz',
        'title' => 'Yangiliklar',
        'slug' => 'yangiliklar',
    ]);
    $post->delete();

    expect(BlogCategoryResource::uniqueSlug('yangiliklar', 'uz'))->toBe('yangiliklar-2')
        ->and(BlogPostResource::uniqueSlug('yangiliklar', 'uz'))->toBe('yangiliklar-2');
});

it('soft deletes blog records from management routes so the trash view can restore them', function () {
    $admin = User::factory()->admin()->create();
    $category = createBlogCategory($admin, [
        'slug' => 'delete-me-category',
    ]);
    $post = createBlogPost($admin, [
        'slug' => 'delete-me-post',
    ]);

    $this->actingAs($admin)
        ->delete('/uz/dashboard/blog/'.$post->getKey())
        ->assertRedirect('/uz/dashboard/blog');

    $this->actingAs($admin)
        ->delete('/uz/dashboard/blog/categories/'.$category->getKey())
        ->assertRedirect('/uz/dashboard/blog/categories');

    // The dashboard delete is the same soft delete the admin trash view restores from;
    // a permanent purge stays behind the Filament force-delete action.
    expect(BlogPost::query()->whereKey($post->getKey())->exists())->toBeFalse()
        ->and(BlogPost::withTrashed()->whereKey($post->getKey())->exists())->toBeTrue()
        ->and(BlogCategory::query()->whereKey($category->getKey())->exists())->toBeFalse()
        ->and(BlogCategory::withTrashed()->whereKey($category->getKey())->exists())->toBeTrue();
});

it('uses clean uuid image urls for blog images', function () {
    $author = User::factory()->create();

    $asset = MediaAsset::query()->create([
        'user_id' => $author->getKey(),
        'disk' => 'public',
        'path' => 'blog/blog-cover/test-cover.webp',
        'original_name' => 'test-cover.webp',
        'mime_type' => 'image/webp',
        'size_bytes' => 10,
        'kind' => 'blog-cover',
    ]);

    $post = createBlogPost($author, [
        'cover_image_media_id' => $asset->getKey(),
    ])->load('coverImage');

    expect($post->cover_url)
        ->toStartWith('/uz/images/'.$asset->uuid)
        ->not->toContain('.webp')
        ->not->toContain('/storage/');
});

it('renders compact blog index and related article cards', function () {
    $author = User::factory()->create();
    $category = createBlogCategory($author, [
        'locale' => 'uz',
        'title' => "Ta'lim va AI yangiliklari",
        'slug' => 'talim-ai-yangiliklari',
    ]);

    $post = createBlogPost($author, [
        'category_id' => $category->getKey(),
        'locale' => 'uz',
        'title' => "O'yinli mashqlar darsdagi faollikni oshiradi",
        'slug' => 'oyinli-mashqlar-faollik',
        'published_at' => now()->subHour(),
    ]);

    createBlogPost($author, [
        'category_id' => $category->getKey(),
        'locale' => 'uz',
        'title' => 'AI savodxonligi endi alohida konikma',
        'slug' => 'ai-savodxonligi-endi-alohida-konikma',
        'published_at' => now()->subHours(2),
    ]);

    $this->get('/uz/blog')
        ->assertOk()
        ->assertSee('xl:grid-cols-4', false)
        ->assertSee('aspect-[16/10]', false)
        ->assertSee('line-clamp-2', false);

    // The detached back chip and the category chip are still gone; the route
    // upward is now the header tile and the category is one link in the
    // metadata line, not a chip of its own.
    $this->get('/uz/blog/'.$post->slug)
        ->assertOk()
        ->assertSee('dashboard-page-tile--back', false)
        ->assertSee('href="'.$category->publicUrl().'"', false)
        ->assertSee('blog-related-list', false)
        ->assertSee('blog-related-item', false)
        ->assertDontSee('aspect-[16/9]', false);
});

it('renders a parsable Article JSON-LD block on a blog post', function () {
    $author = User::factory()->create();
    $post = createBlogPost($author, [
        'locale' => 'uz',
        'title' => 'Structured data post',
        'slug' => 'structured-data-post',
        'published_at' => now()->subMinutes(10),
    ]);

    $content = $this->get('/uz/blog/'.$post->slug)->assertOk()->getContent();

    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $content, $matches);

    $article = collect($matches[1])
        ->map(fn (string $block): ?array => json_decode(trim($block), true))
        ->filter(fn (?array $decoded): bool => ($decoded['@type'] ?? null) === 'Article')
        ->first();

    expect($article)->not->toBeNull()
        ->and($article)->toHaveKey('@context')
        ->and($article['@context'])->toBe('https://schema.org')
        ->and($article['headline'])->toBe('Structured data post');
});

it('still renders the Article JSON-LD when the stored title holds an invalid byte', function () {
    $author = User::factory()->create();
    $post = createBlogPost($author, [
        'locale' => 'uz',
        'title' => 'Buzilgan '."\xB1".' sarlavha',
        'slug' => 'invalid-byte-post',
        'published_at' => now()->subMinutes(10),
    ]);

    $content = $this->get('/uz/blog/'.$post->slug)->assertOk()->getContent();

    preg_match_all('#<script type="application/ld\+json">(.*?)</script>#s', $content, $matches);

    $article = collect($matches[1])
        ->map(fn (string $block): ?array => json_decode(trim($block), true))
        ->filter(fn (?array $decoded): bool => ($decoded['@type'] ?? null) === 'Article')
        ->first();

    expect($article)->not->toBeNull()
        ->and($article['@context'])->toBe('https://schema.org');
});

it('records a blog post view without moving the post timestamp', function () {
    $author = User::factory()->create();
    $post = createBlogPost($author, [
        'locale' => 'uz',
        'title' => 'Freshness post',
        'slug' => 'freshness-post',
        'published_at' => now()->subMinutes(10),
    ]);

    $before = now()->subDays(5)->startOfSecond();
    DB::table('blog_posts')->where('id', $post->getKey())->update(['updated_at' => $before]);

    $this->get('/uz/blog/'.$post->slug)->assertOk();

    $updated = $post->fresh();

    expect($updated->views_count)->toBe(1)
        ->and($updated->updated_at->equalTo($before))->toBeTrue();
});

it('titles the blog index for search in each language and keeps the visible heading', function (string $locale, string $seoTitle): void {
    $html = $this->get('/'.$locale.'/blog')->assertOk()->getContent();

    expect($html)->toContain('<title>'.e($seoTitle.' - EduGames.uz').'</title>')
        ->and(trans('blog.seo_title', [], $locale))->toBe($seoTitle)
        ->and($html)->not->toContain('<h1 class="dashboard-page-title">'.e($seoTitle));
})->with([
    ['uz', "O'qituvchilar uchun blog: dars, metodika va o'yinlar"],
    ['ru', 'Блог для учителей: уроки, методика и игры'],
    ['en', 'Teacher blog: lessons, methods and games'],
    ['de', 'Blog für Lehrkräfte: Unterricht, Methodik und Spiele'],
    ['es', 'Blog para docentes: clases, metodología y juegos'],
]);

it('links every mapped article to a page a guest can open in each language', function (string $locale): void {
    $author = User::factory()->create();

    foreach (config('edugames.blog.game_links') as $translationKey => $path) {
        $post = createBlogPost($author, ['translation_key' => $translationKey, 'locale' => $locale, 'slug' => 'post-'.Str::lower($translationKey)]);
        $href = Localization::path($path, $locale);

        $html = $this->get('/'.$locale.'/blog/'.$post->slug)->assertOk()->getContent();
        preg_match('/<a href="([^"]*)" class="blog-game-card.*?<\/a>/s', $html, $card);

        expect($card[1] ?? null)->toBe($href)
            ->and($card[0])->toContain(e(trans($path === '/games' ? 'blog.game_card.action_all' : 'blog.game_card.action', [], $locale)))
            ->and($card[0])->not->toContain('seo.pages.')
            ->and($html)->toContain(e(trans('blog.game_card.heading', [], $locale)));

        $this->get($href)->assertOk();
    }
})->with(['uz', 'ru', 'en', 'de', 'es']);

it('takes the card text from the strings the target page already uses', function (): void {
    $author = User::factory()->create();
    $hub = createBlogPost($author, ['translation_key' => blogGameKey('/games/baraban'), 'locale' => 'ru', 'slug' => 'hub']);
    $demo = createBlogPost($author, ['translation_key' => blogGameKey('/games/tug-of-war/math'), 'locale' => 'ru', 'slug' => 'demo']);

    $this->get('/ru/blog/'.$hub->slug)->assertOk()
        ->assertSee('Игра «Барабан»')
        ->assertDontSee('Игра «Барабан» - EduGames.uz')
        ->assertSee(trans('seo.pages.games_baraban_hub.description', [], 'ru'));
    $this->get('/ru/blog/'.$demo->slug)->assertOk()
        ->assertSee(trans('games.tug_of_war_title', ['title' => 'Математика'], 'ru'))
        ->assertSee('Демо-игра по арифметическим действиям, логическим заданиям и сравнению чисел.');
});

it('shows no game card on a post outside the map', function (): void {
    $post = createBlogPost(User::factory()->create(), ['slug' => 'no-card']);

    $this->get('/uz/blog/'.$post->slug)->assertOk()
        ->assertDontSee('blog-game-card', false)
        ->assertDontSee(trans('blog.game_card.heading', [], 'uz'));
});

it('names the platform author with a job title and keeps any other author as is', function (): void {
    $platform = User::factory()->create(['name' => 'Platform | Account']);
    $other = User::factory()->create(['name' => 'Boshqa | Muallif']);
    config()->set('edugames.blog.platform_author.id', (int) $platform->getKey());

    $own = createBlogPost($platform, ['slug' => 'own-post']);
    $foreign = createBlogPost($other, ['slug' => 'foreign-post']);

    $author = function (string $slug): array {
        $html = $this->get('/uz/blog/'.$slug)->assertOk()->getContent();
        preg_match_all('/<script type="application\/ld\+json">(.*?)<\/script>/s', $html, $blocks);

        return collect($blocks[1])->map(fn (string $json): mixed => json_decode($json, true))
            ->firstWhere('@type', 'Article')['author'];
    };

    expect($author->call($this, $own->slug))->toBe(['@type' => 'Person', 'name' => 'Qobilbek', 'jobTitle' => 'CEO'])
        ->and($author->call($this, $foreign->slug))->toBe(['@type' => 'Person', 'name' => 'Boshqa | Muallif']);
});

function createBlogCategory(User $author, array $overrides = []): BlogCategory
{
    return BlogCategory::query()->create(array_merge([
        'public_id' => (string) Str::ulid(),
        'translation_key' => (string) Str::ulid(),
        'created_by_id' => $author->getKey(),
        'locale' => 'uz',
        'title' => 'Default category',
        'slug' => 'default-category-'.Str::lower((string) Str::ulid()),
        'description' => null,
        'image_media_id' => null,
        'sort_order' => 0,
        'is_active' => true,
    ], $overrides));
}

function createBlogPost(User $author, array $overrides = []): BlogPost
{
    return BlogPost::query()->create(array_merge([
        'public_id' => (string) Str::ulid(),
        'translation_key' => (string) Str::ulid(),
        'author_id' => $author->getKey(),
        'category_id' => null,
        'locale' => 'uz',
        'title' => 'Default blog post',
        'slug' => 'default-blog-post-'.Str::lower((string) Str::ulid()),
        'excerpt' => 'Default excerpt',
        'content' => '<p>Default content</p>',
        'cover_image_media_id' => null,
        'views_count' => 0,
        'is_featured' => false,
        'is_published' => true,
        'published_at' => now()->subHour(),
        'meta_title' => null,
        'meta_description' => null,
        'reading_time_minutes' => 1,
    ], $overrides));
}

/**
 * SEO-03 (`2026-09-24-seo.md`): a locale the page has no translation in gets no hreflang
 * alternate, on each of the two blog page types, while the language switcher still falls back
 * to the index. x-default follows the default locale's translation, or the page itself.
 */
it('emits no hreflang alternate for a locale a blog page is not translated into', function (string $type): void {
    $author = User::factory()->create();
    $key = (string) Str::ulid();

    if ($type === 'category') {
        createBlogCategory($author, ['translation_key' => $key, 'locale' => 'ru', 'title' => 'Novosti', 'slug' => 'novosti']);
        createBlogCategory($author, ['translation_key' => $key, 'locale' => 'en', 'title' => 'News', 'slug' => 'news']);
        $path = '/ru/blog/category/novosti';
    } else {
        createBlogPost($author, ['translation_key' => $key, 'locale' => 'ru', 'title' => 'Novost', 'slug' => 'novost']);
        createBlogPost($author, ['translation_key' => $key, 'locale' => 'en', 'title' => 'News item', 'slug' => 'news-item']);
        $path = '/ru/blog/novost';
    }

    $html = $this->get($path)->assertOk()->getContent();

    expect($html)->toContain('hreflang="ru"')
        ->and($html)->toContain('hreflang="en"')
        ->and($html)->not->toContain('hreflang="uz"')
        ->and($html)->not->toContain('hreflang="de"')
        ->and($html)->toContain('hreflang="x-default" href="http://localhost'.$path.'"')
        ->and($html)->toContain('/uz/blog');
})->with(['category', 'post']);

it('names no other language from the second page of a blog list on', function (string $path): void {
    $author = User::factory()->create();
    $category = createBlogCategory($author, ['locale' => 'uz', 'title' => 'Yangiliklar', 'slug' => 'yangiliklar']);

    foreach (range(1, 10) as $number) {
        createBlogPost($author, ['category_id' => $category->getKey(), 'locale' => 'uz', 'title' => 'Maqola '.$number]);
    }

    $this->get($path)
        ->assertOk()
        ->assertSee('<link rel="canonical" href="http://localhost'.$path.'">', false)
        ->assertSee('hreflang="uz" href="http://localhost'.$path.'"', false)
        ->assertSee('hreflang="x-default" href="http://localhost'.$path.'"', false);

    $this->get($path.'?page=2')
        ->assertOk()
        ->assertSee('<link rel="canonical" href="http://localhost'.$path.'?page=2">', false)
        ->assertDontSee('hreflang=', false);
})->with(['index' => '/uz/blog', 'category' => '/uz/blog/category/yangiliklar']);
