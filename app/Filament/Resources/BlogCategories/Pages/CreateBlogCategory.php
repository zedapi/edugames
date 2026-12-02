<?php

namespace App\Filament\Resources\BlogCategories\Pages;

use App\Filament\Resources\BlogCategories\BlogCategoryResource;
use App\Models\BlogCategory;
use App\Services\Admin\AdminTranslationAutofillService;
use App\Services\Blog\BlogManagementService;
use Filament\Actions\Action;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CreateBlogCategory extends CreateRecord
{
    protected static string $resource = BlogCategoryResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('autofillTranslations')
                ->label(__('admin.translation.action'))
                ->icon('heroicon-o-language')
                ->color('gray')
                ->modalDescription(__('admin.translation.description'))
                ->form([
                    Toggle::make('overwrite_existing')
                        ->label(__('admin.translation.overwrite_existing'))
                        ->helperText(__('admin.translation.overwrite_existing_help'))
                        ->default(false),
                ])
                ->action(fn (array $data): mixed => $this->autofillTranslations((bool) ($data['overwrite_existing'] ?? false))),
        ];
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        if (isset($data['translations'])) {
            return $data;
        }

        return BlogCategoryResource::normalizeFormData($data);
    }

    protected function handleRecordCreation(array $data): BlogCategory
    {
        $service = app(BlogManagementService::class);

        if (! isset($data['translations'])) {
            return $service->createCategory(auth()->user(), $data);
        }

        $rows = BlogCategoryResource::localizedRows($data['translations']);

        if ($rows === []) {
            throw ValidationException::withMessages([
                'translations' => __('admin.validation.localized_required'),
            ]);
        }

        $sortOrder = $data['sort_order'] ?? BlogCategoryResource::nextSortOrder();
        $translationKey = (string) Str::ulid();
        $firstRecord = null;

        foreach ($rows as $row) {
            $payload = BlogCategoryResource::normalizeFormData([
                ...$data,
                ...$row,
                'translation_key' => $translationKey,
                'sort_order' => $sortOrder,
            ]);

            unset($payload['translations']);

            $record = $service->createCategory(auth()->user(), $payload);
            $firstRecord ??= $record;
        }

        return $firstRecord;
    }

    private function autofillTranslations(bool $overwriteExisting): void
    {
        $state = $this->form->getRawState();
        $translations = is_array($state['translations'] ?? null) ? $state['translations'] : [];
        $sourceLocale = (string) config('edugames.admin_translation.source_locale', config('app.locale', 'uz'));
        $fieldTypes = [
            'title' => 'text',
            'description' => 'text',
        ];
        $service = app(AdminTranslationAutofillService::class);

        if (! $service->hasSourceContent($translations, $sourceLocale, $fieldTypes)) {
            Notification::make()
                ->title(__('admin.translation.source_required'))
                ->danger()
                ->send();

            return;
        }

        $result = $service->autofill(
            $translations,
            $sourceLocale,
            array_keys(BlogCategoryResource::localeOptions()),
            $fieldTypes,
            $overwriteExisting,
        );

        $state['translations'] = $result['translations'];
        $this->form->fill($state);

        $translatedLocales = $result['translated_locales'] ?? [];
        $errors = $result['errors'] ?? [];

        if ($translatedLocales === [] && $errors === []) {
            Notification::make()
                ->title(__('admin.translation.no_changes_title'))
                ->body(__('admin.translation.no_changes_body'))
                ->warning()
                ->send();

            return;
        }

        if ($errors !== []) {
            Notification::make()
                ->title(__('admin.translation.partial_title'))
                ->body(__('admin.translation.partial_body', [
                    'count' => count($translatedLocales),
                    'locales' => implode(', ', array_map('strtoupper', array_keys($errors))),
                ]))
                ->warning()
                ->send();

            return;
        }

        Notification::make()
            ->title(__('admin.translation.completed_title'))
            ->body(__('admin.translation.completed_body', ['count' => count($translatedLocales)]))
            ->success()
            ->send();
    }
}
