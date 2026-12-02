<?php

namespace App\Filament\Resources\SupportCannedReplies\Pages;

use App\Filament\Resources\SupportCannedReplies\SupportCannedReplyResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ManageRecords;
use Illuminate\Support\Facades\Auth;

class ManageSupportCannedReplies extends ManageRecords
{
    protected static string $resource = SupportCannedReplyResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->icon('heroicon-o-plus-circle')
                ->mutateDataUsing(fn (array $data): array => [...$data, 'created_by_id' => Auth::id()]),
        ];
    }
}
