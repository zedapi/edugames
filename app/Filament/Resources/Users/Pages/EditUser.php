<?php

namespace App\Filament\Resources\Users\Pages;

use App\Filament\Resources\Users\UserResource;
use App\Models\User;
use App\Services\Admin\AdminAuditLogService;
use App\Services\Auth\AdminUserManagementService;
use App\Services\Auth\DeviceSessionService;
use Filament\Actions\Action;
use Filament\Actions\DeleteAction;
use Filament\Facades\Filament;
use Filament\Forms\Components\TextInput;
use Filament\Notifications\Notification;
use Filament\Resources\Pages\EditRecord;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;
use Illuminate\Validation\Rules\Password;
use Illuminate\Validation\ValidationException;

class EditUser extends EditRecord
{
    protected static string $resource = UserResource::class;

    protected array $originalRoleIds = [];

    protected array $originalRoleNames = [];

    protected bool $shouldForceReauthentication = false;

    protected function beforeValidate(): void
    {
        $this->originalRoleIds = $this->roleIdsFor($this->record);
        $this->originalRoleNames = $this->roleNamesFor($this->record);
    }

    protected function getHeaderActions(): array
    {
        return [
            Action::make('change_password')
                ->authorize(fn (): bool => UserResource::canEdit($this->record))
                ->label(__('admin.actions.change_password'))
                ->icon('heroicon-o-key')
                ->schema([
                    TextInput::make('password')
                        ->label(__('admin.fields.password'))
                        ->password()
                        ->revealable()
                        ->required()
                        ->minLength(8)
                        ->rules([Password::min(8)->letters()->numbers()]),
                    TextInput::make('password_confirmation')
                        ->label(__('auth.confirm_password'))
                        ->password()
                        ->revealable()
                        ->required()
                        ->same('password'),
                ])
                ->modalHeading(__('admin.users.confirmations.password_change.heading'))
                ->modalDescription(fn (): string => __('admin.users.confirmations.password_change.description', [
                    'user' => $this->recordDisplayName(),
                ]))
                ->modalSubmitActionLabel(__('admin.users.confirmations.password_change.submit'))
                ->modalCancelActionLabel(__('admin.actions.cancel'))
                ->action(function (array $data): void {
                    app(AdminUserManagementService::class)->changePassword(
                        auth()->user(),
                        $this->record,
                        (string) ($data['password'] ?? ''),
                    );

                    Notification::make()
                        ->success()
                        ->title(__('admin.users.password_changed'))
                        ->send();

                    if ($this->forceReauthenticationIfCurrentRecord()) {
                        return;
                    }

                    $this->record = $this->record->fresh();
                }),
            Action::make('toggle_verify')
                ->authorize(fn (): bool => UserResource::canEdit($this->record))
                ->label(fn (): string => $this->record->isVerified()
                    ? __('admin.actions.unverify_user')
                    : __('admin.actions.verify_user'))
                ->icon('heroicon-o-check-badge')
                ->color(fn (): string => $this->record->isVerified() ? 'warning' : 'success')
                ->requiresConfirmation()
                ->modalHeading(fn (): string => $this->confirmationHeading('verify'))
                ->modalDescription(fn (): string => $this->confirmationDescription('verify'))
                ->modalSubmitActionLabel(fn (): string => $this->confirmationSubmitLabel('verify'))
                ->modalCancelActionLabel(__('admin.actions.cancel'))
                ->action(function (): void {
                    $isVerified = app(AdminUserManagementService::class)->toggleVerify(auth()->user(), $this->record);

                    Notification::make()
                        ->success()
                        ->title($isVerified ? __('admin.users.verified') : __('admin.users.unverified'))
                        ->send();

                    $this->record = $this->record->fresh();
                }),
            Action::make('toggle_ban')
                ->authorize(fn (): bool => UserResource::canEdit($this->record)
                    && auth()->id() !== $this->record->getKey())
                ->visible(fn (): bool => auth()->id() !== $this->record->getKey())
                ->label(fn (): string => $this->record->isBanned()
                    ? __('admin.actions.unban_user')
                    : __('admin.actions.ban_user'))
                ->icon(fn (): string => $this->record->isBanned() ? 'heroicon-o-lock-open' : 'heroicon-o-no-symbol')
                ->color(fn (): string => $this->record->isBanned() ? 'success' : 'danger')
                ->requiresConfirmation()
                ->modalHeading(fn (): string => $this->confirmationHeading('ban'))
                ->modalDescription(fn (): string => $this->confirmationDescription('ban'))
                ->modalSubmitActionLabel(fn (): string => $this->confirmationSubmitLabel('ban'))
                ->modalCancelActionLabel(__('admin.actions.cancel'))
                ->action(function (): void {
                    $isBanned = app(AdminUserManagementService::class)->toggleBan(auth()->user(), $this->record);

                    Notification::make()
                        ->success()
                        ->title($isBanned ? __('admin.users.banned') : __('admin.users.unbanned'))
                        ->send();

                    $this->record = $this->record->fresh();
                }),
            Action::make('request_password_reset')
                ->authorize(fn (): bool => UserResource::canEdit($this->record))
                ->label(__('admin.actions.request_password_reset'))
                ->icon('heroicon-o-arrow-path')
                ->requiresConfirmation()
                ->modalHeading(__('admin.users.confirmations.password_reset.heading'))
                ->modalDescription(fn (): string => __('admin.users.confirmations.password_reset.description', [
                    'user' => $this->recordDisplayName(),
                ]))
                ->modalSubmitActionLabel(__('admin.users.confirmations.password_reset.submit'))
                ->modalCancelActionLabel(__('admin.actions.cancel'))
                ->action(function (): void {
                    try {
                        app(AdminUserManagementService::class)->requestPasswordReset(auth()->user(), $this->record);
                    } catch (ValidationException $exception) {
                        Notification::make()
                            ->danger()
                            ->title((string) collect($exception->errors())->flatten()->first())
                            ->send();

                        return;
                    }

                    Notification::make()
                        ->success()
                        ->title(__('admin.users.password_reset_sent'))
                        ->send();
                }),
            DeleteAction::make()
                ->icon('heroicon-o-trash')
                ->modalDescription(fn (): string => __('filament-actions::modal.confirmation').' '.__('admin.users.delete_renewal_note'))
                ->using(function (User $record): bool {
                    try {
                        return app(AdminUserManagementService::class)->softDeleteByAdmin(auth()->user(), $record);
                    } catch (ValidationException $exception) {
                        Notification::make()
                            ->danger()
                            ->title((string) collect($exception->errors())->flatten()->first())
                            ->send();

                        return false;
                    }
                }),
        ];
    }

    protected function mutateFormDataBeforeSave(array $data): array
    {
        unset($data['password']);

        return $data;
    }

    protected function handleRecordUpdate(Model $record, array $data): Model
    {
        if (! $record instanceof User) {
            throw new AuthorizationException;
        }

        app(AdminUserManagementService::class)->updateAccountDetails(Auth::user(), $record, $data);

        return $record;
    }

    protected function afterSave(): void
    {
        $profileData = [
            'display_name' => $this->record->name,
        ];

        if (filled($this->record->locale)) {
            $profileData['locale'] = $this->record->locale;
        }

        $this->record->profile()->updateOrCreate([], $profileData);

        $this->handleRoleSecurityRefresh();
    }

    protected function getRedirectUrl(): ?string
    {
        if ($this->shouldForceReauthentication) {
            return Filament::getPanel(config('admin.panel.id'))?->getLoginUrl()
                ?? \App\Support\AdminSupport::panelUrl('login');
        }

        return parent::getRedirectUrl();
    }

    private function handleRoleSecurityRefresh(): void
    {
        $record = $this->record->fresh(['roles']);

        if (! $record instanceof User) {
            return;
        }

        $currentRoleIds = $this->roleIdsFor($record);

        if ($currentRoleIds === $this->originalRoleIds) {
            return;
        }

        $currentRoleNames = $this->roleNamesFor($record);

        app(AdminAuditLogService::class)->record(
            Auth::user(),
            $record,
            'user.roles_changed',
            __('admin.audit.summaries.roles_changed'),
            before: ['roles' => $this->originalRoleNames],
            after: ['roles' => $currentRoleNames],
        );

        app(DeviceSessionService::class)->revokeAllSessionsForUser($record);
        $this->originalRoleIds = $currentRoleIds;
        $this->originalRoleNames = $currentRoleNames;

        if (Auth::id() !== $record->getKey()) {
            return;
        }

        Auth::logout();
        request()->session()->invalidate();
        request()->session()->regenerateToken();
        $this->shouldForceReauthentication = true;
    }

    private function roleIdsFor(User $user): array
    {
        $roles = $user->relationLoaded('roles')
            ? $user->roles
            : $user->roles()->get();

        return $roles
            ->pluck('id')
            ->map(fn (mixed $id): string => (string) $id)
            ->sort()
            ->values()
            ->all();
    }

    private function roleNamesFor(User $user): array
    {
        $roles = $user->relationLoaded('roles')
            ? $user->roles
            : $user->roles()->get();

        return $roles
            ->pluck('name')
            ->map(fn (mixed $name): string => (string) $name)
            ->sort()
            ->values()
            ->all();
    }

    private function confirmationHeading(string $type): string
    {
        return __('admin.users.confirmations.'.$this->confirmationKey($type).'.heading');
    }

    private function confirmationDescription(string $type): string
    {
        return __('admin.users.confirmations.'.$this->confirmationKey($type).'.description', [
            'user' => $this->recordDisplayName(),
        ]);
    }

    private function confirmationSubmitLabel(string $type): string
    {
        return __('admin.users.confirmations.'.$this->confirmationKey($type).'.submit');
    }

    private function confirmationKey(string $type): string
    {
        return match ($type) {
            'ban' => $this->record->isBanned() ? 'unban' : 'ban',
            default => $this->record->isVerified() ? 'unverify' : 'verify',
        };
    }

    private function recordDisplayName(): string
    {
        return collect([
            filled($this->record->username) ? '@'.$this->record->username : null,
            $this->record->name,
            $this->record->email,
        ])
            ->filter()
            ->first() ?: '#'.$this->record->getKey();
    }

    private function forceReauthenticationIfCurrentRecord(): bool
    {
        if (Auth::id() !== $this->record->getKey()) {
            return false;
        }

        Auth::logout();
        request()->session()->invalidate();
        request()->session()->regenerateToken();
        $this->shouldForceReauthentication = true;
        $this->redirect($this->getRedirectUrl(), navigate: false);

        return true;
    }
}
