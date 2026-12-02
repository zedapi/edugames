<?php

namespace App\Filament\Resources\BlogPosts\Schemas;

use App\Filament\Resources\BlogPosts\BlogPostResource;
use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Support\UploadPolicy;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\FileUpload;
use Filament\Forms\Components\Placeholder;
use Filament\Forms\Components\RichEditor;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Illuminate\Support\HtmlString;

class BlogPostForm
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
                    ->icon('heroicon-o-newspaper')
                    ->columns(2)
                    ->visibleOn('edit')
                    ->schema([
                        Select::make('locale')
                            ->label(__('admin.fields.locale'))
                            ->prefixIcon('heroicon-o-language')
                            ->options(BlogPostResource::localeOptions())
                            ->required()
                            ->native(false),
                        Select::make('category_id')
                            ->label(__('admin.fields.category'))
                            ->prefixIcon('heroicon-o-tag')
                            ->options(fn (Get $get): array => BlogCategory::query()
                                ->where('locale', $get('locale'))
                                ->where('is_active', true)
                                ->orderBy('title')
                                ->pluck('title', 'id')
                                ->all())
                            ->searchable()
                            ->preload()
                            ->native(false),
                        TextInput::make('title')
                            ->label(__('admin.fields.title'))
                            ->prefixIcon('heroicon-o-newspaper')
                            ->required()
                            ->maxLength(180),
                        Textarea::make('excerpt')
                            ->label(__('admin.fields.excerpt'))
                            ->rows(3)
                            ->maxLength(600)
                            ->columnSpanFull(),
                        RichEditor::make('content')
                            ->label(__('admin.fields.content'))
                            ->required()
                            ->toolbarButtons(self::editorToolbar())
                            ->extraInputAttributes(['style' => 'min-height: 24rem'])
                            ->columnSpanFull(),
                    ]),
                Section::make(__('admin.sections.media'))
                    ->icon('heroicon-o-photo')
                    ->schema([
                        Placeholder::make('current_cover')
                            ->label(__('admin.fields.current_image'))
                            ->visible(fn (?BlogPost $record): bool => filled($record?->cover_url))
                            ->content(fn (?BlogPost $record): HtmlString => new HtmlString(
                                sprintf(
                                    '<div style="display:flex;align-items:center;justify-content:center;max-width:520px;height:292px;border:1px solid #e5e7eb;border-radius:12px;background:#f9fafb;padding:12px"><img src="%s" alt="%s" style="display:block;max-width:100%%;max-height:100%%;object-fit:contain" /></div>',
                                    e(url((string) $record?->cover_url)),
                                    e((string) $record?->title),
                                ),
                            )),
                        FileUpload::make('cover_image')
                            ->label(__('admin.fields.cover_image'))
                            ->image()
                            ->imageAspectRatio('16:9')
                            ->imagePreviewHeight('14rem')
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
                Section::make(__('admin.sections.publication'))
                    ->icon('heroicon-o-calendar-days')
                    ->columns(2)
                    ->schema([
                        Toggle::make('is_featured')
                            ->label(__('admin.fields.is_featured'))
                            ->default(false)
                            ->inline(false),
                        Toggle::make('is_published')
                            ->label(__('admin.fields.is_published'))
                            ->default(false)
                            ->live()
                            ->afterStateUpdated(function (Set $set, bool $state): void {
                                if ($state) {
                                    return;
                                }

                                $set('schedule_enabled', false);
                                $set('published_at', null);
                            })
                            ->inline(false),
                        Toggle::make('schedule_enabled')
                            ->label(__('blog.schedule'))
                            ->default(fn (?BlogPost $record): bool => (bool) ($record?->published_at?->isFuture()))
                            ->dehydrated(false)
                            ->live()
                            ->afterStateUpdated(function (Set $set, bool $state): void {
                                if ($state) {
                                    $set('is_published', true);
                                }
                            })
                            ->inline(false),
                        DateTimePicker::make('published_at')
                            ->label(__('admin.fields.published_at'))
                            ->prefixIcon('heroicon-o-calendar-days')
                            ->seconds(false)
                            ->required(fn (Get $get): bool => (bool) $get('schedule_enabled'))
                            ->minDate(now())
                            ->visible(fn (Get $get): bool => (bool) $get('schedule_enabled'))
                            ->dehydrated(fn (Get $get): bool => (bool) $get('schedule_enabled'))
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

        return collect(BlogPostResource::localeOptions())
            ->map(fn (string $label, string $locale): Tab => Tab::make($label)
                ->icon('heroicon-o-language')
                ->schema([
                    Select::make("translations.{$locale}.category_id")
                        ->label(__('admin.fields.category'))
                        ->prefixIcon('heroicon-o-tag')
                        ->options(fn (): array => BlogCategory::query()
                            ->where('locale', $locale)
                            ->where('is_active', true)
                            ->orderBy('title')
                            ->pluck('title', 'id')
                            ->all())
                        ->searchable()
                        ->preload()
                        ->native(false),
                    TextInput::make("translations.{$locale}.title")
                        ->label(__('admin.fields.title'))
                        ->prefixIcon('heroicon-o-newspaper')
                        ->required($locale === $defaultLocale)
                        ->maxLength(180),
                    Textarea::make("translations.{$locale}.excerpt")
                        ->label(__('admin.fields.excerpt'))
                        ->rows(3)
                        ->maxLength(600)
                        ->columnSpanFull(),
                    RichEditor::make("translations.{$locale}.content")
                        ->label(__('admin.fields.content'))
                        ->required($locale === $defaultLocale)
                        ->toolbarButtons(self::editorToolbar())
                        ->extraInputAttributes(['style' => 'min-height: 18rem'])
                        ->columnSpanFull(),
                ])
                ->columns(2))
            ->values()
            ->all();
    }

    private static function editorToolbar(): array
    {
        return [
            ['bold', 'italic', 'underline', 'strike', 'link'],
            ['h2', 'h3'],
            ['blockquote', 'codeBlock', 'bulletList', 'orderedList'],
            ['undo', 'redo'],
        ];
    }
}
