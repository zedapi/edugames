<?php

namespace App\Filament\Resources\PremiumOfferCampaigns\Pages;

use App\Filament\Resources\PremiumOfferCampaigns\PremiumOfferCampaignResource;
use App\Models\PremiumOfferCampaign;
use Filament\Resources\Pages\EditRecord;

class EditPremiumOfferCampaign extends EditRecord
{
    protected static string $resource = PremiumOfferCampaignResource::class;

    /**
     * No delete action: the rows a campaign owns are what a paid offer is attributed to, and
     * the cooldowns it set are held on the buyer. Closing it is the kill switch, not deletion.
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        $record = $this->getRecord();

        return PremiumOfferCampaignResource::normalizeFormData(
            $data,
            $record instanceof PremiumOfferCampaign ? $record : null,
        );
    }
}
