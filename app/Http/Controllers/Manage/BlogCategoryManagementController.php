<?php

namespace App\Http\Controllers\Manage;

use App\Http\Controllers\Controller;
use App\Http\Requests\Blog\ManageBlogCategoryRequest;
use App\Models\BlogCategory;
use App\Services\Blog\BlogManagementService;
use App\Support\QueryParam;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\View\View;

class BlogCategoryManagementController extends Controller
{
    public function __construct(
        private readonly BlogManagementService $blog,
    ) {}

    public function index(Request $request): View
    {
        $locale = QueryParam::string($request, 'locale');

        $categories = BlogCategory::query()
            ->withCount('posts')
            ->when($locale !== '', fn ($query) => $query->where('locale', $locale))
            ->orderBy('locale')
            ->orderBy('sort_order')
            ->orderBy('title')
            ->paginate(12)
            ->withQueryString();

        return view('pages.blog.manage.categories.index', [
            'title' => __('blog.manage_categories'),
            'categories' => $categories,
            'filterLocale' => $locale,
        ]);
    }

    public function create(): View
    {
        return view('pages.blog.manage.categories.form', [
            'title' => __('blog.create_category'),
            'category' => new BlogCategory([
                'locale' => app()->getLocale(),
                'is_active' => true,
                'sort_order' => 0,
            ]),
            'formAction' => route('blog.manage.categories.store', ['locale' => app()->getLocale()]),
            'formMethod' => 'POST',
        ]);
    }

    public function store(ManageBlogCategoryRequest $request): RedirectResponse
    {
        $this->blog->createCategory($request->user(), $request->validated());

        return redirect()
            ->route('blog.manage.categories.index', ['locale' => app()->getLocale()])
            ->with('status', __('blog.category_created'));
    }

    public function edit(string $locale, BlogCategory $category): View
    {
        return view('pages.blog.manage.categories.form', [
            'title' => __('blog.edit_category'),
            'category' => $category->load('image'),
            'formAction' => route('blog.manage.categories.update', ['locale' => app()->getLocale(), 'category' => $category]),
            'formMethod' => 'PUT',
        ]);
    }

    public function update(ManageBlogCategoryRequest $request, string $locale, BlogCategory $category): RedirectResponse
    {
        $this->blog->updateCategory($category, $request->user(), $request->validated());

        return redirect()
            ->route('blog.manage.categories.index', ['locale' => app()->getLocale()])
            ->with('status', __('blog.category_updated'));
    }

    public function destroy(string $locale, BlogCategory $category): RedirectResponse
    {
        $this->blog->deleteCategory($category);

        return redirect()
            ->route('blog.manage.categories.index', ['locale' => app()->getLocale()])
            ->with('status', __('blog.category_deleted'));
    }
}
