<?php

namespace App\Filament\Resources\Organizations\Pages;

use App\Filament\Resources\Organizations\OrganizationResource;
use App\Models\Organization;
use App\Services\Organizations\OrganizationService;
use Filament\Resources\Pages\EditRecord;

class EditOrganization extends EditRecord
{
    protected static string $resource = OrganizationResource::class;

    private ?int $previousOwnerId = null;

    protected function beforeSave(): void
    {
        /** @var Organization $organization */
        $organization = $this->record;

        $this->previousOwnerId = (int) $organization->getOriginal('owner_user_id');
    }

    protected function afterSave(): void
    {
        /** @var Organization $organization */
        $organization = $this->record;

        app(OrganizationService::class)->syncOwnerMembership($organization, $this->previousOwnerId);
    }
}
