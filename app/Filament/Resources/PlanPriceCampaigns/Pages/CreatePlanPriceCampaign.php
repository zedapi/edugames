<?php

namespace App\Filament\Resources\PlanPriceCampaigns\Pages;

use App\Filament\Resources\PlanPriceCampaigns\PlanPriceCampaignResource;
use Filament\Resources\Pages\CreateRecord;

class CreatePlanPriceCampaign extends CreateRecord
{
    protected static string $resource = PlanPriceCampaignResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return PlanPriceCampaignResource::normalizeFormData($data);
    }
}
