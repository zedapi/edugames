<?php

namespace App\Filament\Resources\OrganizationLeads\Pages;

use App\Filament\Resources\OrganizationLeads\OrganizationLeadResource;
use Filament\Actions\ViewAction;
use Filament\Resources\Pages\EditRecord;

class EditOrganizationLead extends EditRecord
{
    protected static string $resource = OrganizationLeadResource::class;

    protected function getHeaderActions(): array
    {
        return [
            ViewAction::make(),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     * @return array<string, mixed>
     */
    protected function mutateFormDataBeforeSave(array $data): array
    {
        return OrganizationLeadResource::reconcileConversion($data);
    }

    protected function getRedirectUrl(): string
    {
        return $this->getResource()::getUrl('view', ['record' => $this->getRecord()]);
    }
}
