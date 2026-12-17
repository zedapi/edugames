<?php

namespace App\Filament\Resources\ChessArenas\Pages;

use App\Filament\Resources\ChessArenas\ChessArenaResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListChessArenas extends ListRecords
{
    protected static string $resource = ChessArenaResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make(),
        ];
    }
}
