<?php

namespace App\Filament\Resources\ChessArenas\Pages;

use App\Filament\Resources\ChessArenas\ChessArenaResource;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;

class EditChessArena extends EditRecord
{
    protected static string $resource = ChessArenaResource::class;

    protected function beforeSave(): void
    {
        if ($this->getRecord()->fresh()?->hasStarted() !== false) {
            Notification::make()
                ->danger()
                ->title(__('admin.chess_admin.validation.already_started'))
                ->send();

            $this->halt();
        }
    }
}
