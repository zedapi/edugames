@extends('layouts.app')

@section('content')
    @if ($errors->any())
        <div class="mb-6 rounded-2xl border border-error-200 bg-error-50 px-4 py-3 text-sm text-error-700 dark:border-error-500/30 dark:bg-error-500/10 dark:text-error-200">
            {{ $errors->first() }}
        </div>
    @endif

    <form method="post" action="{{ $formAction }}" enctype="multipart/form-data" class="space-y-6">
        @csrf
        @if ($formMethod !== 'POST')
            @method($formMethod)
        @endif

        <section class="rounded-2xl border border-gray-200 bg-white p-5 shadow-theme-xs dark:border-gray-800 dark:bg-white/[0.03]">
            <div class="grid gap-6 md:grid-cols-2">
                <div>
                    <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('blog.locale') }}<span class="text-error-500">*</span></label>
                    <select name="locale" class="h-11 w-full rounded-xl border border-gray-300 bg-white px-3 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                        @foreach (\App\Support\Localization::enabled() as $locale => $meta)
                            <option value="{{ $locale }}" @selected(old('locale', $category->locale) === $locale)>{{ $meta['native'] }}</option>
                        @endforeach
                    </select>
                </div>

                <div>
                    <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('blog.manage_sort_order') }}</label>
                    <input type="number" min="0" name="sort_order" value="{{ old('sort_order', $category->sort_order) }}" class="h-11 w-full rounded-xl border border-gray-300 bg-white px-3 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                </div>

                <div class="md:col-span-2">
                    <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('blog.title') }}<span class="text-error-500">*</span></label>
                    <input id="blog-category-title" type="text" name="title" value="{{ old('title', $category->title) }}" class="h-11 w-full rounded-xl border border-gray-300 bg-white px-3 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                </div>

                <div class="md:col-span-2">
                    <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('blog.slug') }}</label>
                    <input id="blog-category-slug" type="text" name="slug" value="{{ old('slug', $category->slug) }}" class="h-11 w-full rounded-xl border border-gray-300 bg-white px-3 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                </div>

                <div class="md:col-span-2">
                    <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('blog.description') }}</label>
                    <textarea name="description" rows="5" class="w-full rounded-2xl border border-gray-300 bg-white px-4 py-3 text-sm leading-7 text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">{{ old('description', $category->description) }}</textarea>
                </div>

                <div class="md:col-span-2">
                    <label class="mb-2 block text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('blog.image') }}</label>
                    <input type="file" name="image" accept=".jpg,.jpeg,.png,.webp" class="block w-full rounded-xl border border-gray-300 bg-white px-3 py-3 text-sm text-gray-700 dark:border-gray-700 dark:bg-gray-900 dark:text-gray-200">
                    @if ($category->image_url)
                        <div class="mt-4">
                            <p class="mb-2 text-sm font-medium text-gray-700 dark:text-gray-300">{{ __('blog.current_image') }}</p>
                            <div class="flex h-40 w-full items-center justify-center rounded-2xl border border-gray-200 bg-gray-50 p-3 dark:border-gray-700 dark:bg-gray-900/40 sm:w-72">
                                <img src="{{ $category->image_url }}" alt="{{ $category->title }}" class="max-h-full max-w-full object-contain" />
                            </div>
                            <label class="mt-3 inline-flex items-center gap-2 text-sm text-gray-700 dark:text-gray-300">
                                <input type="checkbox" name="remove_image" value="1" class="h-4 w-4 rounded border-gray-300 text-brand-500 dark:border-gray-600 dark:bg-gray-900">
                                <x-menu.icon name="trash" class="h-4 w-4 text-gray-400" aria-hidden="true" />
                                {{ __('blog.remove_image') }}
                            </label>
                        </div>
                    @endif
                </div>

                <div class="md:col-span-2">
                    <label class="inline-flex items-center gap-3 text-sm font-medium text-gray-700 dark:text-gray-300">
                        <input type="checkbox" name="is_active" value="1" @checked(old('is_active', $category->is_active ?? true)) class="h-4 w-4 rounded border-gray-300 text-brand-500 focus:ring-brand-500">
                        {{ __('blog.is_active') }}
                    </label>
                </div>
            </div>
        </section>

        <div class="flex flex-wrap gap-3">
            <button type="submit" class="inline-flex items-center justify-center rounded-xl bg-brand-500 px-5 py-3 text-sm font-medium text-white transition hover:bg-brand-600">
                {{ $formMethod === 'POST' ? __('blog.save') : __('blog.update') }}
            </button>
            <a href="{{ route('blog.manage.categories.index', ['locale' => app()->getLocale()]) }}" class="inline-flex items-center justify-center rounded-xl border border-gray-200 px-5 py-3 text-sm font-medium text-gray-700 transition hover:bg-gray-50 dark:border-gray-700 dark:text-gray-300 dark:hover:bg-white/5">
                {{ __('blog.cancel') }}
            </a>
        </div>
    </form>
@endsection

@push('scripts')
    <script nonce="{{ $cspNonce }}">
        document.addEventListener('DOMContentLoaded', () => {
            const titleInput = document.getElementById('blog-category-title');
            const slugInput = document.getElementById('blog-category-slug');
            let slugTouched = Boolean(slugInput?.value);

            if (!titleInput || !slugInput) {
                return;
            }

            const slugify = (value) => value
                .toString()
                .normalize('NFKD')
                .replace(/[\u0300-\u036f]/g, '')
                .toLowerCase()
                .replace(/[^a-z0-9]+/g, '-')
                .replace(/^-+|-+$/g, '');

            titleInput.addEventListener('input', () => {
                if (!slugTouched) {
                    slugInput.value = slugify(titleInput.value);
                }
            });

            slugInput.addEventListener('input', () => {
                slugTouched = slugInput.value.trim() !== '';
            });
        });
    </script>
@endpush
