<?php

namespace App\Http\Controllers\Manage;

use App\Http\Controllers\Controller;
use App\Http\Requests\Blog\ManageBlogPostRequest;
use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Services\Blog\BlogManagementService;
use App\Support\Localization;
use App\Support\QueryParam;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class BlogManagementController extends Controller
{
    public function __construct(
        private readonly BlogManagementService $blog,
    ) {}

    public function index(Request $request): View
    {
        $filters = [
            'locale' => Localization::normalize(QueryParam::nullable($request, 'locale')) ?? '',
            'category' => QueryParam::int($request, 'category'),
            'status' => QueryParam::string($request, 'status'),
        ];

        $posts = BlogPost::query()
            ->with(['author', 'category'])
            ->when($filters['locale'] !== '', fn ($query) => $query->where('locale', $filters['locale']))
            ->when($filters['category'] > 0, fn ($query) => $query->where('category_id', $filters['category']))
            ->when($filters['status'] === 'draft', fn ($query) => $query->where(function ($q) {
                $q->where('is_published', false)->orWhereNull('published_at');
            }))
            ->when($filters['status'] === 'scheduled', fn ($query) => $query->where('is_published', true)->where('published_at', '>', now()))
            ->when($filters['status'] === 'published', fn ($query) => $query->where('is_published', true)->whereNotNull('published_at')->where('published_at', '<=', now()))
            ->orderByDesc('updated_at')
            ->paginate(12)
            ->withQueryString();

        return view('pages.blog.manage.index', [
            'title' => __('blog.manage_title'),
            'posts' => $posts,
            'filters' => $filters,
            'categories' => BlogCategory::query()->active()->orderBy('locale')->orderBy('title')->get(),
        ]);
    }

    public function create(): View
    {
        return view('pages.blog.manage.form', [
            'title' => __('blog.create_post'),
            'post' => new BlogPost([
                'locale' => app()->getLocale(),
                'is_featured' => false,
                'is_published' => false,
            ]),
            'categories' => BlogCategory::query()->active()->orderBy('locale')->orderBy('title')->get(),
            'formAction' => route('blog.manage.store', ['locale' => app()->getLocale()]),
            'formMethod' => 'POST',
        ]);
    }

    public function store(ManageBlogPostRequest $request): RedirectResponse
    {
        $this->blog->createPost($request->user(), $request->validated());

        return redirect()
            ->route('blog.manage.index', ['locale' => app()->getLocale()])
            ->with('status', __('blog.post_created'));
    }

    public function edit(string $locale, BlogPost $post): View
    {
        return view('pages.blog.manage.form', [
            'title' => __('blog.edit_post'),
            'post' => $post->load(['category', 'coverImage']),
            'categories' => BlogCategory::query()->active()->orderBy('locale')->orderBy('title')->get(),
            'formAction' => route('blog.manage.update', ['locale' => app()->getLocale(), 'post' => $post]),
            'formMethod' => 'PUT',
        ]);
    }

    public function update(ManageBlogPostRequest $request, string $locale, BlogPost $post): RedirectResponse
    {
        $this->blog->updatePost($post, $request->user(), $request->validated());

        return redirect()
            ->route('blog.manage.index', ['locale' => app()->getLocale()])
            ->with('status', __('blog.post_updated'));
    }

    public function destroy(string $locale, BlogPost $post): RedirectResponse
    {
        $this->blog->deletePost($post);

        return redirect()
            ->route('blog.manage.index', ['locale' => app()->getLocale()])
            ->with('status', __('blog.post_deleted'));
    }
}
