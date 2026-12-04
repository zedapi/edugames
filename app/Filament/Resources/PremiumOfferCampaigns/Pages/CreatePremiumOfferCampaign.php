<?php

namespace App\Filament\Resources\PremiumOfferCampaigns\Pages;

use App\Filament\Resources\PremiumOfferCampaigns\PremiumOfferCampaignResource;
use Filament\Resources\Pages\CreateRecord;

class CreatePremiumOfferCampaign extends CreateRecord
{
    protected static string $resource = PremiumOfferCampaignResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return PremiumOfferCampaignResource::normalizeFormData($data);
    }
}
