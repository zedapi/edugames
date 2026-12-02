<?php

namespace App\Filament\Resources\Organizations\Pages;

use App\Enums\OrganizationRole;
use App\Enums\SeatStatus;
use App\Filament\Resources\Organizations\OrganizationResource;
use App\Filament\Resources\Organizations\Schemas\OrganizationForm;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Services\Organizations\OrganizationAuditService;
use App\Services\Organizations\OrganizationService;
use Filament\Resources\Pages\CreateRecord;

class CreateOrganization extends CreateRecord
{
    protected static string $resource = OrganizationResource::class;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        return OrganizationForm::withGeneratedIdentity($data);
    }

    /**
     * The purchase flow gives an organization a join code and an owner membership.
     * An admin-created one needs both too, or the console has no administrator and
     * the join code cannot be shared.
     */
    protected function afterCreate(): void
    {
        /** @var Organization $organization */
        $organization = $this->record;

        app(OrganizationService::class)->rotateJoinCode($organization, auth()->user(), audit: false);

        OrganizationMember::query()->firstOrCreate(
            [
                'organization_id' => $organization->getKey(),
                'user_id' => $organization->owner_user_id,
            ],
            [
                'role' => OrganizationRole::Owner->value,
                'seat_status' => SeatStatus::Removed->value,
                'joined_via' => 'admin',
            ],
        );

        app(OrganizationAuditService::class)->record(
            $organization,
            'organization.created',
            auth()->id(),
            (int) $organization->owner_user_id,
            ['channel' => 'admin'],
        );
    }
}
