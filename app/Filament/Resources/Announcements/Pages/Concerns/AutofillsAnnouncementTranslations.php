<?php

namespace App\Filament\Resources\Announcements\Pages\Concerns;

use App\Filament\Resources\Announcements\AnnouncementResource;
use App\Services\Admin\AdminTranslationAutofillService;
use Filament\Actions\Action;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;

trait AutofillsAnnouncementTranslations
{
    protected function autofillTranslationsAction(): Action
    {
        return Action::make('autofillTranslations')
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
            ->action(fn (array $data): mixed => $this->autofillTranslations((bool) ($data['overwrite_existing'] ?? false)));
    }

    private function autofillTranslations(bool $overwriteExisting): void
    {
        $state = $this->form->getRawState();
        $translations = is_array($state['translations'] ?? null) ? $state['translations'] : [];
        $sourceLocale = (string) config('edugames.admin_translation.source_locale', config('app.locale', 'uz'));
        $fieldTypes = AnnouncementResource::translationFieldTypes();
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
            array_keys(AnnouncementResource::localeOptions()),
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
