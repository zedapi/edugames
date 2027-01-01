<?php

namespace App\Http\Controllers;

use App\Http\Controllers\Concerns\RedirectsPastLastPage;
use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Services\Blog\BlogViewService;
use App\Services\Games\TugOfWarDemoCatalog;
use App\Support\Localization;
use App\Support\QueryParam;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Str;
use Illuminate\View\View;

class BlogController extends Controller
{
    use RedirectsPastLastPage;

    public function __construct(
        private readonly BlogViewService $views,
        private readonly TugOfWarDemoCatalog $demos,
    ) {}

    public function index(Request $request): RedirectResponse|View
    {
        $sort = $this->normalizeSort(QueryParam::nullable($request, 'sort'));
        $locale = app()->getLocale();

        $posts = BlogPost::query()
            ->with(['author:id,name,is_verified', 'category', 'coverImage'])
            ->forLocale($locale)
            ->published()
            ->when($sort === 'popular', fn ($query) => $query->orderByDesc('views_count')->orderByDesc('published_at'))
            ->when($sort === 'latest', fn ($query) => $query->orderByDesc('published_at')->orderByDesc('id'))
            ->paginate(9)
            ->withQueryString();

        if ($redirect = $this->redirectPastLastPage($posts)) {
            return $redirect;
        }

        $categories = $this->categoryNavigation($locale);

        return view('pages.blog.index', [
            'title' => __('blog.page_title'),
            'seo' => [
                'title' => __('blog.seo_title').' - EduGames.uz',
                'description' => __('blog.page_description'),
                'canonical' => url()->current(),
                'page' => $posts,
                'alternates' => $posts->currentPage() === 1,
            ],
            'posts' => $posts,
            'categories' => $categories,
            'selectedCategory' => null,
            'sort' => $sort,
        ]);
    }

    public function category(Request $request, string $locale, string $slug): RedirectResponse|View
    {
        $sort = $this->normalizeSort(QueryParam::nullable($request, 'sort'));
        $category = BlogCategory::query()
            ->forLocale(app()->getLocale())
            ->active()
            ->where('slug', $slug)
            ->firstOrFail();

        $posts = BlogPost::query()
            ->with(['author:id,name,is_verified', 'category', 'coverImage'])
            ->forLocale(app()->getLocale())
            ->published()
            ->where('category_id', $category->getKey())
            ->when($sort === 'popular', fn ($query) => $query->orderByDesc('views_count')->orderByDesc('published_at'))
            ->when($sort === 'latest', fn ($query) => $query->orderByDesc('published_at')->orderByDesc('id'))
            ->paginate(9)
            ->withQueryString();

        if ($redirect = $this->redirectPastLastPage($posts)) {
            return $redirect;
        }

        return view('pages.blog.index', [
            'title' => $category->title,
            'seo' => [
                'title' => $category->title.' - '.__('blog.page_title'),
                'description' => $category->description ?: __('blog.page_description'),
                'canonical' => url()->current(),
                'page' => $posts,
                'alternates' => $posts->currentPage() === 1,
            ],
            'posts' => $posts,
            'categories' => $this->categoryNavigation(app()->getLocale()),
            'selectedCategory' => $category,
            'sort' => $sort,
        ]);
    }

    public function show(Request $request, string $locale, string $slug): View
    {
        $post = BlogPost::query()
            ->with(['author:id,name,is_verified', 'category', 'coverImage'])
            ->forLocale(app()->getLocale())
            ->published()
            ->where('slug', $slug)
            ->firstOrFail();

        $this->views->record($post, $request);
        $post->refresh();
        $post->loadMissing(['author:id,name,is_verified', 'category', 'coverImage']);

        $relatedPosts = BlogPost::query()
            ->with(['category', 'coverImage'])
            ->forLocale(app()->getLocale())
            ->published()
            ->whereKeyNot($post->getKey())
            ->when(
                $post->category_id,
                fn ($query) => $query->where('category_id', $post->category_id),
                fn ($query) => $query->orderByDesc('published_at')
            )
            ->orderByDesc('published_at')
            ->limit(3)
            ->get();

        $viewerReaction = $request->user() === null ? 0 : (int) (\App\Models\BlogPostReaction::query()
            ->where('blog_post_id', $post->getKey())
            ->where('user_id', $request->user()->getKey())
            ->value('value') ?? 0);

        return view('pages.blog.show', [
            'title' => $post->title,
            'viewerReaction' => $viewerReaction,
            'seo' => [
                'title' => ($post->meta_title ?: $post->title).' - EduGames.uz',
                'description' => $post->meta_description ?: $post->excerpt ?: __('blog.page_description'),
                'canonical' => url()->current(),
                'type' => 'article',
                'image' => $post->cover_url,
                'og_title' => $post->meta_title ?: $post->title,
                'og_description' => $post->meta_description ?: $post->excerpt ?: __('blog.page_description'),
                'article_published_time' => $post->published_at?->toAtomString(),
                'article_modified_time' => $post->updated_at?->toAtomString(),
            ],
            'post' => $post,
            'relatedPosts' => $relatedPosts,
            'gameCard' => $this->gameCard($post),
        ]);
    }

    /**
     * @return array{url: string, title: string, text: string, action: string}|null
     */
    private function gameCard(BlogPost $post): ?array
    {
        $path = config('edugames.blog.game_links.'.$post->translation_key);

        if (! is_string($path)) {
            return null;
        }

        $locale = (string) $post->locale;

        if (Str::startsWith($path, '/games/tug-of-war/')) {
            $demo = $this->demos->demo(Str::after($path, '/games/tug-of-war/'), $locale);

            if ($demo === null) {
                return null;
            }

            $title = __('games.tug_of_war_title', ['title' => $demo['title']], $locale);
            $text = $demo['description'];
        } else {
            $key = 'seo.pages.'.($path === '/games' ? 'games_index' : 'games_'.Str::after($path, '/games/').'_hub');
            $title = Str::before((string) __($key.'.title', [], $locale), ' - '.__('seo.site_name', [], $locale));
            $text = __($key.'.description', [], $locale);
        }

        return [
            'url' => Localization::path($path, $locale),
            'title' => (string) $title,
            'text' => (string) $text,
            'action' => (string) __($path === '/games' ? 'blog.game_card.action_all' : 'blog.game_card.action', [], $locale),
        ];
    }

    private function categoryNavigation(string $locale)
    {
        return BlogCategory::query()
            ->forLocale($locale)
            ->active()
            ->withCount([
                'posts as published_posts_count' => fn ($query) => $query->forLocale($locale)->published(),
            ])
            ->orderBy('sort_order')
            ->orderBy('title')
            ->get();
    }

    private function normalizeSort(?string $value): string
    {
        return in_array($value, ['latest', 'popular'], true) ? $value : 'latest';
    }
}
