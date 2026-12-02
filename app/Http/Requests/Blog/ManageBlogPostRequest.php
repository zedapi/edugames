<?php

namespace App\Http\Requests\Blog;

use App\Models\BlogPost;
use App\Support\Localization;
use App\Support\UploadPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ManageBlogPostRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-blog') ?? false;
    }

    public function rules(): array
    {
        /** @var BlogPost|null $post */
        $post = $this->route('post');
        $locale = Localization::normalize($this->input('locale')) ?? Localization::defaultLocale();

        return [
            'locale' => ['required', 'string', Rule::in(Localization::enabledLocales())],
            'category_id' => [
                'nullable',
                'integer',
                Rule::exists('blog_categories', 'id')
                    ->where(fn ($query) => $query->where('locale', $locale)->where('is_active', true)),
            ],
            'title' => ['required', 'string', 'max:180'],
            'slug' => [
                'required',
                'string',
                'max:200',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('blog_posts', 'slug')
                    ->where(fn ($query) => $query->where('locale', $locale))
                    ->ignore($post?->getKey()),
            ],
            'excerpt' => ['nullable', 'string', 'max:600'],
            'content' => ['required', 'string'],
            'cover_image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp,avif', 'max:'.((int) config('edugames.media.photo_max_kb', UploadPolicy::DEFAULT_IMAGE_MAX_KB))],
            'remove_cover_image' => ['nullable', 'boolean'],
            'is_featured' => ['nullable', 'boolean'],
            'is_published' => ['nullable', 'boolean'],
            'published_at' => ['nullable', 'date'],
            'meta_title' => ['nullable', 'string', 'max:180'],
            'meta_description' => ['nullable', 'string', 'max:320'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $title = trim((string) $this->input('title'));
        $slug = Str::slug(trim((string) $this->input('slug')));

        if ($slug === '' && $title !== '') {
            $slug = Str::slug($title);
        }

        $categoryId = $this->input('category_id');
        $publishedAt = trim((string) $this->input('published_at'));

        $this->merge([
            'locale' => Localization::normalize($this->input('locale')),
            'category_id' => $categoryId === null || $categoryId === '' ? null : (int) $categoryId,
            'title' => $title,
            'slug' => $slug,
            'excerpt' => trim((string) $this->input('excerpt')) ?: '',
            'content' => trim((string) $this->input('content')),
            'is_featured' => $this->boolean('is_featured'),
            'is_published' => $this->boolean('is_published'),
            'published_at' => $publishedAt !== '' ? $publishedAt : null,
            'meta_title' => trim((string) $this->input('meta_title')) ?: null,
            'meta_description' => trim((string) $this->input('meta_description')) ?: null,
        ]);
    }
}
