<?php

namespace App\Filament\Resources\OnlineGameRoomReports\Pages;

use App\Filament\Resources\OnlineGameRoomReports\OnlineGameRoomReportResource;
use Filament\Resources\Pages\ListRecords;

class ListOnlineGameRoomReports extends ListRecords
{
    protected static string $resource = OnlineGameRoomReportResource::class;

    protected function getHeaderActions(): array
    {
        return [];
    }
}
