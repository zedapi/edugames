<?php

namespace App\Http\Requests\Blog;

use App\Models\BlogCategory;
use App\Support\Localization;
use App\Support\UploadPolicy;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

class ManageBlogCategoryRequest extends FormRequest
{
    public function authorize(): bool
    {
        return $this->user()?->can('manage-blog') ?? false;
    }

    public function rules(): array
    {
        /** @var BlogCategory|null $category */
        $category = $this->route('category');
        $locale = Localization::normalize($this->input('locale')) ?? Localization::defaultLocale();

        return [
            'locale' => ['required', 'string', Rule::in(Localization::enabledLocales())],
            'title' => ['required', 'string', 'max:160'],
            'slug' => [
                'required',
                'string',
                'max:180',
                'regex:/^[a-z0-9]+(?:-[a-z0-9]+)*$/',
                Rule::unique('blog_categories', 'slug')
                    ->where(fn ($query) => $query->where('locale', $locale))
                    ->ignore($category?->getKey()),
            ],
            'description' => ['nullable', 'string', 'max:2000'],
            'image' => ['nullable', 'image', 'mimes:jpg,jpeg,png,webp,avif', 'max:'.((int) config('edugames.media.photo_max_kb', UploadPolicy::DEFAULT_IMAGE_MAX_KB))],
            'remove_image' => ['nullable', 'boolean'],
            'sort_order' => ['nullable', 'integer', 'min:0', 'max:65535'],
            'is_active' => ['nullable', 'boolean'],
        ];
    }

    protected function prepareForValidation(): void
    {
        $title = trim((string) $this->input('title'));
        $slug = Str::slug(trim((string) $this->input('slug')));

        if ($slug === '' && $title !== '') {
            $slug = Str::slug($title);
        }

        $this->merge([
            'locale' => Localization::normalize($this->input('locale')),
            'title' => $title,
            'slug' => $slug,
            'description' => trim((string) $this->input('description')) ?: null,
            'sort_order' => $this->input('sort_order') === null || $this->input('sort_order') === ''
                ? 0
                : (int) $this->input('sort_order'),
            'is_active' => $this->boolean('is_active', true),
        ]);
    }
}
