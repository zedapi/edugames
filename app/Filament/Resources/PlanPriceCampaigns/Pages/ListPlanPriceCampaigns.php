<?php

namespace App\Filament\Resources\PlanPriceCampaigns\Pages;

use App\Filament\Resources\PlanPriceCampaigns\PlanPriceCampaignResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPlanPriceCampaigns extends ListRecords
{
    protected static string $resource = PlanPriceCampaignResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->icon('heroicon-o-plus-circle'),
        ];
    }
}
