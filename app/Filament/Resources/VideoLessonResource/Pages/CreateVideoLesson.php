<?php

namespace App\Filament\Resources\VideoLessonResource\Pages;

use App\Filament\Resources\VideoLessonResource;
use App\Models\VideoLesson;
use App\Services\Admin\AdminTranslationAutofillService;
use App\Services\VideoLesson\YouTubeOEmbedService;
use Filament\Actions\Action;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CreateVideoLesson extends CreateRecord
{
    protected static string $resource = VideoLessonResource::class;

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
        return $data;
    }

    protected function handleRecordCreation(array $data): VideoLesson
    {
        if (! isset($data['translations'])) {
            return VideoLesson::query()->create($this->preparePayload(VideoLessonResource::normalizeFormData($data)));
        }

        $rows = VideoLessonResource::localizedRows($data['translations']);

        if ($rows === []) {
            throw ValidationException::withMessages([
                'translations' => __('admin.validation.localized_required'),
            ]);
        }

        $sortOrder = $data['sort_order'] ?? VideoLessonResource::nextSortOrder();
        $firstRecord = null;
        $translationKey = (string) Str::ulid();

        foreach ($rows as $row) {
            $payload = VideoLessonResource::normalizeFormData([
                ...$data,
                ...$row,
                'sort_order' => $sortOrder,
                'translation_key' => $translationKey,
            ]);

            unset($payload['translations']);

            $record = VideoLesson::query()->create($this->preparePayload($payload));
            $firstRecord ??= $record;
        }

        return $firstRecord;
    }

    private function preparePayload(array $data): array
    {
        $data['public_id'] = (string) Str::ulid();
        $data['translation_key'] = $data['translation_key'] ?? (string) Str::ulid();
        $data['creator_id'] = auth()->id();
        $data['youtube_id'] = VideoLesson::extractYoutubeId($data['youtube_url'] ?? '') ?? '';
        $data = array_merge($data, app(YouTubeOEmbedService::class)->fetch($data['youtube_id']));

        if ($data['is_published'] ?? false) {
            $data['published_at'] = $data['published_at'] ?? now();
        } else {
            $data['published_at'] = null;
        }

        return $data;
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
            array_keys(VideoLessonResource::localeOptions()),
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
