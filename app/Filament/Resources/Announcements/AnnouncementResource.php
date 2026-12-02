<?php

namespace App\Filament\Resources\Announcements;

use App\Filament\Resources\Announcements\Pages\CreateAnnouncement;
use App\Filament\Resources\Announcements\Pages\EditAnnouncement;
use App\Filament\Resources\Announcements\Pages\ListAnnouncements;
use App\Filament\Resources\Announcements\Schemas\AnnouncementForm;
use App\Filament\Resources\Announcements\Tables\AnnouncementsTable;
use App\Models\Announcement;
use App\Support\Localization;
use App\Support\NotificationLink;
use BackedEnum;
use Filament\Resources\Resource;
use Filament\Schemas\Schema;
use Filament\Support\Icons\Heroicon;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class AnnouncementResource extends Resource
{
    protected static ?string $model = Announcement::class;

    protected static string|BackedEnum|null $navigationIcon = Heroicon::OutlinedMegaphone;

    protected static ?string $recordTitleAttribute = 'type';

    protected static ?int $navigationSort = 50;

    public static function form(Schema $schema): Schema
    {
        return AnnouncementForm::configure($schema);
    }

    public static function table(Table $table): Table
    {
        return AnnouncementsTable::configure($table);
    }

    public static function getPages(): array
    {
        return [
            'index' => ListAnnouncements::route('/'),
            'create' => CreateAnnouncement::route('/create'),
            'edit' => EditAnnouncement::route('/{record}/edit'),
        ];
    }

    public static function getEloquentQuery(): Builder
    {
        return parent::getEloquentQuery()->with('author');
    }

    public static function localeOptions(): array
    {
        return collect(Localization::enabled())
            ->mapWithKeys(fn (array $locale, string $key): array => [$key => $locale['native'] ?? $key])
            ->all();
    }

    public static function typeOptions(): array
    {
        return [
            'info' => __('admin.announcements.types.info'),
            'success' => __('admin.announcements.types.success'),
            'warning' => __('admin.announcements.types.warning'),
            'danger' => __('admin.announcements.types.danger'),
        ];
    }

    public static function typeLabel(?string $type): string
    {
        return self::typeOptions()[$type] ?? self::typeOptions()['info'];
    }

    public static function typeColor(?string $type): string
    {
        return match ($type) {
            'success' => 'success',
            'warning' => 'warning',
            'danger' => 'danger',
            default => 'info',
        };
    }

    /**
     * @return array<string, 'text'>
     */
    public static function translationFieldTypes(): array
    {
        return [
            'title' => 'text',
            'link_label' => 'text',
            'body' => 'text',
        ];
    }

    public static function normalizeFormData(array $data): array
    {
        $type = (string) ($data['type'] ?? 'info');
        $translations = is_array($data['translations'] ?? null) ? $data['translations'] : [];

        unset($data['translations']);

        $normalized = [
            ...$data,
            'type' => in_array($type, Announcement::TYPES, true) ? $type : 'info',
            'link_url' => NotificationLink::normalize($data['link_url'] ?? null),
        ];

        foreach (array_keys(self::translationFieldTypes()) as $field) {
            $normalized[$field] = self::normalizeTranslations($translations, $field);
        }

        return $normalized;
    }

    /**
     * @return array<string, array<string, string>>
     */
    public static function formTranslations(?Announcement $record): array
    {
        $translations = [];

        foreach (array_keys(self::localeOptions()) as $locale) {
            foreach (array_keys(self::translationFieldTypes()) as $field) {
                $values = $record?->getAttribute($field);
                $translations[$locale][$field] = is_array($values)
                    ? trim((string) ($values[$locale] ?? ''))
                    : '';
            }
        }

        return $translations;
    }

    /**
     * @param  array<string, mixed>  $translations
     * @return array<string, string>
     */
    private static function normalizeTranslations(array $translations, string $field): array
    {
        return collect($translations)
            ->only(array_keys(self::localeOptions()))
            ->map(fn (mixed $row): string => trim((string) (is_array($row) ? ($row[$field] ?? '') : '')))
            ->filter(fn (string $value): bool => $value !== '')
            ->all();
    }

    public static function getNavigationLabel(): string
    {
        return __('admin.navigation.announcements');
    }

    public static function getPluralModelLabel(): string
    {
        return __('admin.navigation.announcements');
    }

    public static function getModelLabel(): string
    {
        return __('admin.navigation.announcement');
    }

    public static function getNavigationGroup(): ?string
    {
        return __('admin.groups.operations');
    }
}
