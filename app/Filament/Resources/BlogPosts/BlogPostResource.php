<?php

namespace App\Filament\Resources\BlogPosts;

use App\Filament\Resources\BlogPosts\Pages\CreateBlogPost;
use App\Filament\Resources\BlogPosts\Pages\EditBlogPost;
use App\Filament\Resources\BlogPosts\Pages\ListBlogPosts;
use App\Filament\Resources\BlogPosts\Schemas\BlogPostForm;
use App\Filament\Resources\BlogPosts\Tables\BlogPostsTable;
use App\Models\BlogPost;
use App\Support\Localization;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class BlogPostResource extends Resource
{
    protected static ?string $model = BlogPost::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedNewspaper;

    protected static ?string $recordTitleAttribute = 'title';

    protected static ?string $navigationLabel = null;

    protected static ?string $pluralModelLabel = null;

    protected static ?string $modelLabel = null;

    protected static \UnitEnum|string|null $navigationGroup = null;

    protected static ?int $navigationSort = 10;

    public static function form(Schema $schema): Schema
    {
        return BlogPostForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return BlogPostsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListBlogPosts::route('/'),
            'create' => CreateBlogPost::route('/create'),
            'edit' => EditBlogPost::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with(['author', 'category', 'coverImage']);
    }

    public static function localeOptions(): array
    {
        return collect(config('localization.enabled', []))
            ->mapWithKeys(fn (array $locale, string $key) => [$key => $locale['native'] ?? $key])
            ->all();
    }

    public static function normalizeFormData(array $data, ?BlogPost $record = null): array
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
            'excerpt' => trim((string) ($data['excerpt'] ?? '')),
            'content' => trim((string) ($data['content'] ?? '')),
            'meta_title' => blank($data['meta_title'] ?? null) ? null : trim((string) $data['meta_title']),
            'meta_description' => blank($data['meta_description'] ?? null) ? null : trim((string) $data['meta_description']),
            'category_id' => blank($data['category_id'] ?? null) ? null : (int) $data['category_id'],
            'is_featured' => (bool) ($data['is_featured'] ?? false),
            'is_published' => (bool) ($data['is_published'] ?? false),
        ];
    }

    public static function uniqueSlug(string $slug, string $locale, ?int $ignoreId = null): string
    {
        $base = Str::slug($slug) ?: 'post';
        $candidate = $base;
        $suffix = 2;

        while (BlogPost::withTrashed()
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
            $slug = Str::slug(trim((string) ($row['slug'] ?? '')));
            $excerpt = trim((string) ($row['excerpt'] ?? ''));
            $content = trim((string) ($row['content'] ?? ''));
            $metaTitle = trim((string) ($row['meta_title'] ?? ''));
            $metaDescription = trim((string) ($row['meta_description'] ?? ''));

            if ($title === '') {
                continue;
            }

            if ($slug === '' && $title !== '') {
                $slug = Str::slug($title);
            }

            $rows[$locale] = [
                'locale' => $locale,
                'category_id' => blank($row['category_id'] ?? null) ? null : (int) $row['category_id'],
                'title' => $title,
                'slug' => $slug,
                'excerpt' => $excerpt,
                'content' => $content,
                'meta_title' => $metaTitle,
                'meta_description' => $metaDescription,
            ];
        }

        return $rows;
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.blog_posts');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.navigation.blog_posts');
    }

    public static function getModelLabel(): string
    {
        return __('admin.navigation.blog_post');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.content');
    }
}
