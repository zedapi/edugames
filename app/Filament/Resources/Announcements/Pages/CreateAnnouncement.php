<?php

namespace App\Filament\Resources\Announcements\Pages;

use App\Filament\Resources\Announcements\AnnouncementResource;
use App\Filament\Resources\Announcements\Pages\Concerns\AutofillsAnnouncementTranslations;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Facades\Auth;

class CreateAnnouncement extends CreateRecord
{
    use AutofillsAnnouncementTranslations;

    protected static string $resource = AnnouncementResource::class;

    protected function getHeaderActions(): array
    {
        return [
            $this->autofillTranslationsAction(),
        ];
    }

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return [
            ...AnnouncementResource::normalizeFormData($data),
            'created_by' => Auth::id(),
        ];
    }
}
