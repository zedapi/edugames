<?php

namespace App\Filament\Resources\ReadingPassages\Pages;

use App\Filament\Resources\ReadingPassages\ReadingPassageResource;
use App\Services\Reading\ReadingPassageText;
use Filament\Actions\DeleteAction;
use Filament\Actions\RestoreAction;
use Filament\Resources\Pages\EditRecord;

class EditReadingPassage extends EditRecord
{
    protected static string $resource = ReadingPassageResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make(),
            RestoreAction::make(),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $body = ReadingPassageText::normalize((string) ($data['body'] ?? ''));

        return array_merge($data, [
            'body' => $body,
            'word_count' => ReadingPassageText::wordCount($body),
        ]);
    }
}
