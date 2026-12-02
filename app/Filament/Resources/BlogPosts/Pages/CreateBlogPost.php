<?php

namespace App\Filament\Resources\BlogPosts\Pages;

use App\Filament\Resources\BlogPosts\BlogPostResource;
use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Services\Admin\AdminTranslationAutofillService;
use App\Services\Blog\BlogManagementService;
use Filament\Actions\Action;
use Filament\Forms\Components\Toggle;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class CreateBlogPost extends CreateRecord
{
    protected static string $resource = BlogPostResource::class;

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

        return BlogPostResource::normalizeFormData($data);
    }

    protected function handleRecordCreation(array $data): BlogPost
    {
        $service = app(BlogManagementService::class);

        if (! isset($data['translations'])) {
            return $service->createPost(auth()->user(), $data);
        }

        $rows = BlogPostResource::localizedRows($data['translations']);

        if ($rows === []) {
            throw ValidationException::withMessages([
                'translations' => __('admin.validation.localized_required'),
            ]);
        }

        $firstRecord = null;
        $translationKey = (string) Str::ulid();

        foreach ($rows as $row) {
            $payload = BlogPostResource::normalizeFormData([
                ...$data,
                ...$row,
                'translation_key' => $translationKey,
            ]);

            unset($payload['translations']);

            $record = $service->createPost(auth()->user(), $payload);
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
            'excerpt' => 'text',
            'content' => 'html',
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
            array_keys(BlogPostResource::localeOptions()),
            $fieldTypes,
            $overwriteExisting,
        );
        $result['translations'] = $this->syncLocalizedCategories(
            $result['translations'],
            $sourceLocale,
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

    private function syncLocalizedCategories(array $translations, string $sourceLocale, bool $overwriteExisting): array
    {
        $sourceCategoryId = (int) data_get($translations, $sourceLocale.'.category_id');

        if ($sourceCategoryId <= 0) {
            return $translations;
        }

        $sourceCategory = BlogCategory::query()
            ->select(['id', 'translation_key', 'sort_order'])
            ->find($sourceCategoryId);

        if (! $sourceCategory) {
            return $translations;
        }

        foreach (array_keys(BlogPostResource::localeOptions()) as $locale) {
            if ($locale === $sourceLocale) {
                continue;
            }

            $existingCategoryId = (int) data_get($translations, $locale.'.category_id');

            if ($existingCategoryId > 0 && (! $overwriteExisting)) {
                continue;
            }

            $targetCategoryId = BlogCategory::query()
                ->when(
                    filled($sourceCategory->translation_key),
                    fn ($query) => $query->where('translation_key', $sourceCategory->translation_key),
                    fn ($query) => $query->where('sort_order', $sourceCategory->sort_order),
                )
                ->where('locale', $locale)
                ->value('id');

            if ($targetCategoryId) {
                $translations[$locale]['category_id'] = (int) $targetCategoryId;
            }
        }

        return $translations;
    }
}
