<?php

namespace App\Filament\Resources\OrganizationLeads\Pages;

use App\Filament\Resources\OrganizationLeads\OrganizationLeadResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;

class ViewOrganizationLead extends ViewRecord
{
    protected static string $resource = OrganizationLeadResource::class;

    protected function getHeaderActions(): array
    {
        return [
            EditAction::make(),
        ];
    }
}
