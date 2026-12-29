<?php

namespace App\Filament\Resources\Organizations\Pages;

use App\Filament\Resources\Organizations\OrganizationResource;
use Filament\Actions\EditAction;
use Filament\Resources\Pages\ViewRecord;
use Livewire\Attributes\On;

class ViewOrganization extends ViewRecord
{
    public const LICENCE_CHANGED = 'organization-licence-changed';

    protected static string $resource = OrganizationResource::class;

    #[On(self::LICENCE_CHANGED)]
    public function licenceChanged(): void
    {
        $this->getRecord()->refresh();
    }

    protected function getHeaderActions(): array
    {
        return [
            OrganizationResource::grantLicenceAction(),
            OrganizationResource::enterPaymentAction(),
            OrganizationResource::toggleSuspensionAction(),
            EditAction::make()->icon('heroicon-o-pencil-square'),
        ];
    }
}
