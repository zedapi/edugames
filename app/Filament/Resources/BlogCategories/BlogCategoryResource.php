<?php

namespace App\Filament\Resources\BlogCategories;

use App\Filament\Resources\BlogCategories\Pages\CreateBlogCategory;
use App\Filament\Resources\BlogCategories\Pages\EditBlogCategory;
use App\Filament\Resources\BlogCategories\Pages\ListBlogCategories;
use App\Filament\Resources\BlogCategories\Schemas\BlogCategoryForm;
use App\Filament\Resources\BlogCategories\Tables\BlogCategoriesTable;
use App\Models\BlogCategory;
use App\Support\Localization;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class BlogCategoryResource extends Resource
{
    protected static ?string $model = BlogCategory::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedTag;

    protected static ?int $navigationSort = 20;

    protected static ?string $recordTitleAttribute = 'title';

    public static function form(Schema $schema): Schema
    {
        return BlogCategoryForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return BlogCategoriesTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBlogCategories::route('/'),
            'create' => CreateBlogCategory::route('/create'),
            'edit' => EditBlogCategory::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['creator', 'image'])->withCount('posts');
    }

    public static function localeOptions(): array
    {
        return collect(config('localization.enabled', []))
            ->mapWithKeys(fn (array $locale, string $key) => [$key => $locale['native'] ?? $key])
            ->all();
    }

    public static function normalizeFormData(array $data, ?BlogCategory $record = null): array
    {
        $locale = Localization::normalize($data['locale'] ?? null) ?? Localization::defaultLocale();
        $title = trim((string) ($data['title'] ?? ''));
        $slug = Str::slug(trim((string) ($data['slug'] ?? '')));

        if ($slug === '') {
            $slug = $record?->slug ?: Str::slug($title);
        }

        $slug = self::uniqueSlug($slug, $locale, $record?->getKey());

        return [
            ...$data,
            'locale' => $locale,
            'title' => $title,
            'slug' => $slug,
            'description' => blank($data['description'] ?? null) ? null : trim((string) $data['description']),
            'sort_order' => blank($data['sort_order'] ?? null) ? self::nextSortOrder() : (int) $data['sort_order'],
            'is_active' => (bool) ($data['is_active'] ?? false),
        ];
    }

    public static function nextSortOrder(): int
    {
        return ((int) BlogCategory::query()->max('sort_order')) + 10;
    }

    public static function uniqueSlug(string $slug, string $locale, ?int $ignoreId = null): string
    {
        $base = Str::slug($slug) ?: 'category';
        $candidate = $base;
        $suffix = 2;

        while (BlogCategory::withTrashed()
            ->where('locale', $locale)
            ->where('slug', $candidate)
            ->when($ignoreId, fn (Builder $query) => $query->whereKeyNot($ignoreId))
            ->exists()) {
            $candidate = $base.'-'.$suffix++;
        }

        return $candidate;
    }

    public static function localizedRows(array $translations): array
    {
        $rows = [];

        foreach (array_keys(self::localeOptions()) as $locale) {
            $row = $translations[$locale] ?? [];

            if (! is_array($row)) {
                continue;
            }

            $title = trim((string) ($row['title'] ?? ''));
            $description = trim((string) ($row['description'] ?? ''));
            $slug = Str::slug(trim((string) ($row['slug'] ?? '')));

            if ($title === '') {
                continue;
            }

            if ($slug === '' && $title !== '') {
                $slug = Str::slug($title);
            }

            $rows[$locale] = [
                'locale' => $locale,
                'title' => $title,
                'slug' => $slug,
                'description' => $description,
            ];
        }

        return $rows;
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.blog_categories');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.navigation.blog_categories');
    }

    public static function getModelLabel(): string
    {
        return __('admin.navigation.blog_category');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.content');
    }
}
