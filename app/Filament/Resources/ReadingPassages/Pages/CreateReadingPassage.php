<?php

namespace App\Filament\Resources\ReadingPassages\Pages;

use App\Filament\Resources\ReadingPassages\ReadingPassageResource;
use App\Models\ReadingPassage;
use App\Services\Reading\ReadingPassageText;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Str;

class CreateReadingPassage extends CreateRecord
{
    protected static string $resource = ReadingPassageResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        $body = ReadingPassageText::normalize((string) ($data['body'] ?? ''));

        return array_merge($data, [
            'public_id' => (string) Str::uuid(),
            'body' => $body,
            'word_count' => ReadingPassageText::wordCount($body),
            'source' => ReadingPassage::SOURCE_MANUAL,
            'user_id' => auth()->id(),
        ]);
    }
}
