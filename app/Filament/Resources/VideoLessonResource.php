<?php

namespace App\Filament\Resources;

use App\Filament\Resources\VideoLessonResource\Pages;
use App\Models\VideoLesson;
use App\Support\AdminIcon;
use App\Support\Localization;
use BackedEnum;
use Closure;
use Filament\Actions\BulkActionGroup;
use Filament\Actions\DeleteAction;
use Filament\Actions\DeleteBulkAction;
use Filament\Actions\EditAction;
use Filament\Actions\ForceDeleteAction;
use Filament\Actions\ForceDeleteBulkAction;
use Filament\Actions\RestoreAction;
use Filament\Actions\RestoreBulkAction;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Hidden;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Resources\Resource;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Components\Utilities\Get;
use Filament\Schemas\Components\Utilities\Set;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Columns\IconColumn;
use Filament\Tables\Columns\ImageColumn;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TernaryFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class VideoLessonResource extends Resource
{
    protected static ?string $model = VideoLesson::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedPlayCircle;

    protected static \UnitEnum|string|null $navigationGroup = null;

    protected static ?int $navigationSort = 30;

    public static function getNavigationLabel(): string
    {
        return __('videos.manage_title');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.content');
    }

    public static function form(Schema $schema): Schema
    {
        return $schema->components([
            Tabs::make(__('admin.sections.localized_content'))
                ->tabs(self::localizedTabs())
                ->persistTabInQueryString('locale')
                ->columnSpanFull()
                ->visibleOn('create'),

            Section::make(__('videos.section_main'))
                ->icon('heroicon-o-play-circle')
                ->columns(2)
                ->visibleOn('edit')
                ->schema([
                    Select::make('locale')
                        ->label(__('videos.locale'))
                        ->prefixIcon('heroicon-o-language')
                        ->options(self::localeOptions())
                        ->required()
                        ->native(false),

                    TextInput::make('title')
                        ->label(__('videos.field_title'))
                        ->prefixIcon('heroicon-o-play-circle')
                        ->required()
                        ->maxLength(255),

                    Textarea::make('description')
                        ->label(__('videos.field_description'))
                        ->rows(4)
                        ->maxLength(5000)
                        ->columnSpanFull(),
                ]),

            Section::make(__('videos.section_youtube'))
                ->icon('heroicon-o-globe-alt')
                ->schema([
                    TextInput::make('youtube_url')
                        ->label(__('videos.field_youtube_url'))
                        ->prefixIcon('heroicon-o-link')
                        ->required()
                        ->url()
                        ->rules([
                            fn (): Closure => function (string $attribute, mixed $value, Closure $fail): void {
                                if (! VideoLesson::extractYoutubeId((string) $value)) {
                                    $fail(__('videos.youtube_invalid'));
                                }
                            },
                        ])
                        ->maxLength(500)
                        ->placeholder('https://www.youtube.com/watch?v=...')
                        ->helperText(__('videos.youtube_hint'))
                        ->columnSpanFull(),

                    Hidden::make('sort_order')
                        ->default(fn (?VideoLesson $record): int => $record?->sort_order ?? self::nextSortOrder()),
                ]),

            Section::make(__('videos.section_publish'))
                ->icon('heroicon-o-calendar-days')
                ->columns(2)
                ->schema([
                    Toggle::make('is_published')
                        ->label(__('videos.field_is_published'))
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
                        ->label(__('videos.schedule'))
                        ->default(fn (?VideoLesson $record): bool => (bool) ($record?->published_at?->isFuture()))
                        ->dehydrated(false)
                        ->live()
                        ->afterStateUpdated(function (Set $set, bool $state): void {
                            if ($state) {
                                $set('is_published', true);
                            }
                        })
                        ->inline(false),

                    DateTimePicker::make('published_at')
                        ->label(__('videos.field_published_at'))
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

    public static function table(Table $table): Table
    {
        return $table
            ->columns([
                ImageColumn::make('thumbnail')
                    ->label(AdminIcon::label('heroicon-o-photo', __('videos.thumbnail')))
                    ->state(fn (VideoLesson $record): string => $record->thumbnailUrl())
                    ->imageWidth(96)
                    ->imageHeight(54)
                    ->checkFileExistence(false)
                    ->extraImgAttributes(['style' => 'object-fit: cover; border-radius: 10px']),

                TextColumn::make('locale')
                    ->label(AdminIcon::label('heroicon-o-language', __('videos.locale')))
                    ->icon('heroicon-o-language')
                    ->badge()
                    ->sortable(),

                TextColumn::make('title')
                    ->label(AdminIcon::label('heroicon-o-play-circle', __('videos.field_title')))
                    ->icon('heroicon-o-play-circle')
                    ->searchable()
                    ->limit(60),

                TextColumn::make('publication_state')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('admin.fields.status')))
                    ->icon('heroicon-o-check-circle')
                    ->state(fn (VideoLesson $record): string => self::publicationState($record))
                    ->formatStateUsing(fn (string $state): string => __('admin.status.'.$state))
                    ->badge()
                    ->color(fn (string $state): string => match ($state) {
                        'published' => 'success',
                        'scheduled' => 'warning',
                        default => 'gray',
                    }),

                TextColumn::make('oembed_author_name')
                    ->label(AdminIcon::label('heroicon-o-user-circle', __('videos.youtube_channel')))
                    ->placeholder('-')
                    ->toggleable(),

                TextColumn::make('youtube_id')
                    ->label(AdminIcon::label('heroicon-o-finger-print', __('videos.youtube_id')))
                    ->limit(15)
                    ->toggleable(isToggledHiddenByDefault: true),

                IconColumn::make('is_published')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('videos.field_is_published')))
                    ->boolean()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('sort_order')
                    ->label(AdminIcon::label('heroicon-o-numbered-list', __('videos.field_sort_order')))
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),

                TextColumn::make('published_at')
                    ->label(AdminIcon::label('heroicon-o-calendar-days', __('videos.field_published_at')))
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),

                TextColumn::make('creator.name')
                    ->label(AdminIcon::label('heroicon-o-user-circle', __('videos.creator')))
                    ->limit(20)
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('sort_order')
            ->striped()
            ->stackedOnMobile()
            ->paginationPageOptions([10, 25, 50])
            ->filters([
                SelectFilter::make('locale')
                    ->label(AdminIcon::label('heroicon-o-language', __('videos.locale')))
                    ->options(self::localeOptions()),
                TernaryFilter::make('is_published')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('videos.field_is_published'))),
                TrashedFilter::make(),
            ])
            ->actions([
                EditAction::make()
                    ->icon('heroicon-o-pencil-square'),
                DeleteAction::make()
                    ->icon('heroicon-o-trash'),
                RestoreAction::make()
                    ->icon('heroicon-o-arrow-uturn-left'),
                ForceDeleteAction::make()
                    ->icon('heroicon-o-trash'),
            ])
            ->bulkActions([
                BulkActionGroup::make([
                    DeleteBulkAction::make(),
                    RestoreBulkAction::make(),
                    ForceDeleteBulkAction::make(),
                ]),
            ]);
    }

    public static function getPages(): array
    {
        return [
            'index' => Pages\ListVideoLessons::route('/'),
            'create' => Pages\CreateVideoLesson::route('/create'),
            'edit' => Pages\EditVideoLesson::route('/{record}/edit'),
        ];
    }

    public static function localeOptions(): array
    {
        return collect(Localization::enabled())->mapWithKeys(
            fn ($meta, $locale) => [$locale => $meta['native']]
        )->all();
    }

    public static function normalizeFormData(array $data, ?VideoLesson $record = null): array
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
            'is_published' => (bool) ($data['is_published'] ?? false),
        ];
    }

    public static function nextSortOrder(): int
    {
        return ((int) VideoLesson::query()->max('sort_order')) + 10;
    }

    public static function uniqueSlug(string $slug, string $locale, ?int $ignoreId = null): string
    {
        $base = Str::slug($slug) ?: 'video';
        $candidate = $base;
        $suffix = 2;

        while (VideoLesson::withTrashed()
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
            $description = trim((string) ($row['description'] ?? ''));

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

    private static function localizedTabs(): array
    {
        $defaultLocale = config('app.locale', 'uz');

        return collect(self::localeOptions())
            ->map(fn (string $label, string $locale): Tab => Tab::make($label)
                ->icon('heroicon-o-language')
                ->schema([
                    TextInput::make("translations.{$locale}.title")
                        ->label(__('videos.field_title'))
                        ->prefixIcon('heroicon-o-play-circle')
                        ->required($locale === $defaultLocale)
                        ->maxLength(255),
                    Textarea::make("translations.{$locale}.description")
                        ->label(__('videos.field_description'))
                        ->rows(4)
                        ->maxLength(5000)
                        ->columnSpanFull(),
                ])
                ->columns(2))
            ->values()
            ->all();
    }

    private static function publicationState(VideoLesson $record): string
    {
        if (! $record->is_published || ! $record->published_at) {
            return 'draft';
        }

        return $record->published_at->isFuture() ? 'scheduled' : 'published';
    }
}
