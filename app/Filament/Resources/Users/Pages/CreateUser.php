<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\Schemas\UserSubscriptionForm;
use App\Filament\Resources\Users\UserResource;
use App\Services\Billing\AdminSubscriptionManagementService;
use App\Services\Legal\ConsentContext;
use App\Services\Legal\ConsentService;
use App\Support\AdminSupport;
use Filament\Resources\Pages\CreateRecord;

class CreateUser extends CreateRecord
{
    protected static string $resource = UserResource::class;

    /**
     * The panel ships with transactions off, so without this the account commits before
     * `afterCreate()` runs and a refusal there — an unsealed consent (O-109), a role or a
     * subscription that cannot be written — leaves an account that can sign in with no
     * acceptance recorded against it, and burns the address under `users_email_unique`.
     */
    protected ?bool $hasDatabaseTransactions = true;

    protected ?array $pendingSubscriptionData = null;

    protected function mutateFormDataBeforeCreate(array $data): array
    {
        [$subscriptionData, $data] = UserSubscriptionForm::extract($data, 'subscription_');

        if (($subscriptionData['enabled'] ?? false) === true) {
            unset($subscriptionData['enabled']);
            $this->pendingSubscriptionData = $subscriptionData;
        } else {
            $this->pendingSubscriptionData = null;
        }

        unset($data['subscription_enabled']);

        return $data;
    }

    protected function afterCreate(): void
    {
        $this->record->forceFill([
            'password_changed_at' => now(),
        ])->saveQuietly();

        $profileData = [
            'display_name' => $this->record->name,
        ];

        if (filled($this->record->locale)) {
            $profileData['locale'] = $this->record->locale;
        }

        $this->record->profile()->updateOrCreate([], $profileData);

        app(ConsentService::class)->recordRegistrationAcceptance(
            $this->record,
            new ConsentContext('admin_created', (string) ($this->record->locale ?: config('app.locale'))),
        );

        if (AdminSupport::isReady() && ! $this->record->roles()->exists()) {
            $this->record->syncRoles([config('admin.roles.user')]);
        }

        if ($this->pendingSubscriptionData !== null) {
            app(AdminSubscriptionManagementService::class)->createForUser($this->record, $this->pendingSubscriptionData);
        }
    }
}
