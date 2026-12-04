<?php

namespace App\Filament\Resources\PremiumOfferCampaigns\Pages;

use App\Filament\Resources\PremiumOfferCampaigns\PremiumOfferCampaignResource;
use Filament\Actions\CreateAction;
use Filament\Resources\Pages\ListRecords;

class ListPremiumOfferCampaigns extends ListRecords
{
    protected static string $resource = PremiumOfferCampaignResource::class;

    protected function getHeaderActions(): array
    {
        return [
            CreateAction::make()
                ->icon('heroicon-o-plus-circle'),
        ];
    }
}
