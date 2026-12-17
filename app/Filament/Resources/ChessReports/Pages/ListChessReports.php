<?php

namespace App\Filament\Resources\ChessReports\Pages;

use App\Filament\Resources\ChessReports\ChessReportResource;
use Filament\Resources\Pages\ListRecords;

class ListChessReports extends ListRecords
{
    protected static string $resource = ChessReportResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
