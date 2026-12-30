<?php

namespace App\Filament\Resources\Organizations\Pages;

use App\Filament\Resources\Organizations\OrganizationResource;
use App\Models\Organization;
use App\Models\User;
use App\Services\Organizations\OrganizationService;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Support\Facades\Auth;

class EditOrganization extends EditRecord
{
    protected static string $resource = OrganizationResource::class;

    private ?int $previousOwnerId = null;

    private string $previousStatus = '';

    protected function beforeSave(): void
    {
        /** @var Organization $organization */
        $organization = $this->record;

        $this->previousOwnerId = (int) $organization->getOriginal('owner_user_id');
        $this->previousStatus = (string) $organization->getOriginal('status');
    }

    protected function afterSave(): void
    {
        /** @var Organization $organization */
        $organization = $this->record;

        app(OrganizationService::class)->syncOwnerMembership($organization, $this->previousOwnerId);

        $admin = Auth::user();

        if ($admin instanceof User && $organization->wasChanged('status')) {
            app(OrganizationService::class)->recordStatusChange($organization, $this->previousStatus, (string) $organization->status, $admin);
        }
    }
}
