<?php

namespace App\Filament\Resources\BlogCategories\Schemas;

use App\Filament\Resources\BlogCategories\BlogCategoryResource;
use App\Models\BlogCategory;
use App\Support\UploadPolicy;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class BlogCategoryForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Tabs::make(__('admin.sections.localized_content'))
                    ->tabs(self::localizedTabs())
                    ->persistTabInQueryString('locale')
                    ->columnSpanFull()
                    ->visibleOn('create'),
                Section::make(__('admin.sections.content'))
                    ->icon('heroicon-o-tag')
                    ->columns(2)
                    ->visibleOn('edit')
                    ->schema([
                        Select::make('locale')
                            ->label(__('admin.fields.locale'))
                            ->prefixIcon('heroicon-o-language')
                            ->options(BlogCategoryResource::localeOptions())
                            ->required()
                            ->native(false),
                        TextInput::make('title')
                            ->label(__('admin.fields.title'))
                            ->prefixIcon('heroicon-o-tag')
                            ->required()
                            ->maxLength(160),
                        Textarea::make('description')
                            ->label(__('admin.fields.description'))
                            ->rows(4)
                            ->columnSpanFull(),
                    ]),
                Section::make(__('admin.sections.status'))
                    ->icon('heroicon-o-check-circle')
                    ->columns(2)
                    ->schema([
                        Toggle::make('is_active')
                            ->label(__('admin.fields.is_active'))
                            ->default(true)
                            ->inline(false),
                        Hidden::make('sort_order')
                            ->default(fn (?BlogCategory $record): int => $record?->sort_order ?? BlogCategoryResource::nextSortOrder()),
                    ]),
                Section::make(__('admin.sections.media'))
                    ->icon('heroicon-o-photo')
                    ->schema([
                        Placeholder::make('current_image')
                            ->label(__('admin.fields.current_image'))
                            ->visible(fn (?BlogCategory $record): bool => filled($record?->image_url))
                            ->content(fn (?BlogCategory $record): HtmlString => new HtmlString(
                                sprintf(
                                    '<div style="display:flex;align-items:center;justify-content:center;max-width:420px;height:220px;border:1px solid #e5e7eb;border-radius:12px;background:#f9fafb;padding:12px"><img src="%s" alt="%s" style="display:block;max-width:100%%;max-height:100%%;object-fit:contain" /></div>',
                                    e(url((string) $record?->image_url)),
                                    e((string) $record?->title),
                                ),
                            )),
                        FileUpload::make('image')
                            ->label(__('admin.fields.image'))
                            ->image()
                            ->imageAspectRatio('16:9')
                            ->imagePreviewHeight('12rem')
                            ->panelAspectRatio('16:9')
                            ->itemPanelAspectRatio('16:9')
                            ->acceptedFileTypes(['image/jpeg', 'image/png', 'image/webp', 'image/avif'])
                            ->maxSize((int) config('edugames.media.photo_max_kb', UploadPolicy::DEFAULT_IMAGE_MAX_KB))
                            ->storeFiles(false)
                            ->imageEditor()
                            ->imageEditorAspectRatioOptions(['16:9'])
                            ->imageEditorViewportWidth(1280)
                            ->imageEditorViewportHeight(720)
                            ->automaticallyOpenImageEditorForAspectRatio()
                            ->automaticallyResizeImagesMode('contain')
                            ->automaticallyResizeImagesToWidth('1280')
                            ->automaticallyResizeImagesToHeight('720')
                            ->automaticallyUpscaleImagesWhenResizing(false)
                            ->columnSpanFull(),
                    ]),
            ]);
    }

    /**
     * @return array<Tab>
     */
    private static function localizedTabs(): array
    {
        $defaultLocale = config('app.locale', 'uz');

        return collect(BlogCategoryResource::localeOptions())
            ->map(fn (string $label, string $locale): Tab => Tab::make($label)
                ->icon('heroicon-o-language')
                ->schema([
                    TextInput::make("translations.{$locale}.title")
                        ->label(__('admin.fields.title'))
                        ->prefixIcon('heroicon-o-tag')
                        ->required($locale === $defaultLocale)
                        ->maxLength(160),
                    Textarea::make("translations.{$locale}.description")
                        ->label(__('admin.fields.description'))
                        ->rows(4)
                        ->columnSpanFull(),
                ])
                ->columns(2))
            ->values()
            ->all();
    }
}
