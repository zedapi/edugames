<?php

namespace App\Filament\Resources\Announcements\Schemas;

use App\Filament\Resources\Announcements\AnnouncementResource;
use App\Rules\SafeNotificationLink;
use App\Support\Localization;
use Filament\Forms\Components\DateTimePicker;
use Filament\Forms\Components\Select;
use Filament\Forms\Components\Textarea;
use Filament\Forms\Components\TextInput;
use Filament\Forms\Components\Toggle;
use Filament\Schemas\Components\Section;
use Filament\Schemas\Components\Tabs;
use Filament\Schemas\Components\Tabs\Tab;
use Filament\Schemas\Schema;

class AnnouncementForm
{
    public static function configure(Schema $schema): Schema
    {
        return $schema
            ->components([
                Section::make(__('admin.sections.localized_content'))
                    ->icon('heroicon-o-language')
                    ->description(__('admin.announcements.localized_help'))
                    ->schema([
                        Tabs::make(__('admin.sections.localized_content'))
                            ->tabs(self::localizedTabs())
                            ->persistTabInQueryString('locale')
                            ->columnSpanFull(),
                    ]),
                Section::make(__('admin.sections.status'))
                    ->icon('heroicon-o-megaphone')
                    ->columns(2)
                    ->schema([
                        Select::make('type')
                            ->label(__('admin.fields.type'))
                            ->prefixIcon('heroicon-o-tag')
                            ->options(AnnouncementResource::typeOptions())
                            ->default('info')
                            ->required()
                            ->native(false),
                        TextInput::make('link_url')
                            ->label(__('admin.fields.link'))
                            ->prefixIcon('heroicon-o-link')
                            ->helperText(__('admin.announcements.link_help'))
                            ->rules([new SafeNotificationLink])
                            ->maxLength(255),
                        Toggle::make('is_active')
                            ->label(__('admin.fields.is_active'))
                            ->helperText(__('admin.announcements.is_active_help'))
                            ->default(false)
                            ->inline(false),
                        Toggle::make('is_dismissible')
                            ->label(__('admin.announcements.is_dismissible'))
                            ->helperText(__('admin.announcements.is_dismissible_help'))
                            ->default(true)
                            ->inline(false),
                        DateTimePicker::make('starts_at')
                            ->label(__('admin.announcements.starts_at'))
                            ->helperText(__('admin.announcements.starts_at_help'))
                            ->seconds(false)
                            ->native(false),
                        DateTimePicker::make('ends_at')
                            ->label(__('admin.announcements.ends_at'))
                            ->helperText(__('admin.announcements.ends_at_help'))
                            ->seconds(false)
                            ->native(false)
                            ->after('starts_at'),
                    ]),
            ]);
    }

    /**
     * @return array<Tab>
     */
    private static function localizedTabs(): array
    {
        $defaultLocale = Localization::defaultLocale();

        return collect(AnnouncementResource::localeOptions())
            ->map(fn (string $label, string $locale): Tab => Tab::make($label)
                ->icon('heroicon-o-language')
                ->schema([
                    TextInput::make("translations.{$locale}.title")
                        ->label(__('admin.fields.title'))
                        ->prefixIcon('heroicon-o-megaphone')
                        ->required($locale === $defaultLocale)
                        ->maxLength(120),
                    TextInput::make("translations.{$locale}.link_label")
                        ->label(__('admin.announcements.link_label'))
                        ->prefixIcon('heroicon-o-cursor-arrow-rays')
                        ->maxLength(40),
                    Textarea::make("translations.{$locale}.body")
                        ->label(__('admin.fields.message'))
                        ->rows(3)
                        ->maxLength(300)
                        ->columnSpanFull(),
                ])
                ->columns(2))
            ->values()
            ->all();
    }
}
