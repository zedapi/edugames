<?php

namespace App\Filament\Resources\ChessArenas\Pages;

use App\Filament\Resources\ChessArenas\ChessArenaResource;
use Filament\Resources\Pages\CreateRecord;
use Illuminate\Support\Str;

class CreateChessArena extends CreateRecord
{
    protected static string $resource = ChessArenaResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return array_merge($data, [
            'public_id' => (string) Str::uuid(),
            'created_by' => auth()->id(),
        ]);
    }
}
