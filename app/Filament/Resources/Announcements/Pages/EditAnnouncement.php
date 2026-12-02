<?php

namespace App\Filament\Resources\Announcements\Pages;

use App\Filament\Resources\Announcements\AnnouncementResource;
use App\Filament\Resources\Announcements\Pages\Concerns\AutofillsAnnouncementTranslations;
use App\Models\Announcement;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditAnnouncement extends EditRecord
{
    use AutofillsAnnouncementTranslations;

    protected static string $resource = AnnouncementResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->autofillTranslationsAction(),
            DeleteAction::make()
                ->icon('heroicon-o-trash'),
        ];
    }

    protected function mutateFormDataBeforeFill(array $data): array
    {
        $record = $this->record;

        $data['translations'] = AnnouncementResource::formTranslations(
            $record instanceof Announcement ? $record : null,
        );

        return $data;
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        return AnnouncementResource::normalizeFormData($data);
    }
}
