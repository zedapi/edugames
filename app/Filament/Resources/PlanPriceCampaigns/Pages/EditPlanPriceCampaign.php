<?php

namespace App\Filament\Resources\PlanPriceCampaigns\Pages;

use App\Filament\Resources\PlanPriceCampaigns\PlanPriceCampaignResource;
use App\Models\PlanPriceCampaign;
use Filament\Actions\DeleteAction;
use Filament\Resources\Pages\EditRecord;

class EditPlanPriceCampaign extends EditRecord
{
    protected static string $resource = PlanPriceCampaignResource::class;

    protected function getHeaderActions(): array
    {
        return [
            DeleteAction::make()
                ->icon('heroicon-o-trash'),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        $record = $this->getRecord();

        return PlanPriceCampaignResource::normalizeFormData(
            $data,
            $record instanceof PlanPriceCampaign ? $record : null,
        );
    }
}
