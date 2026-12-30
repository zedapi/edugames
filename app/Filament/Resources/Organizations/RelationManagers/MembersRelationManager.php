<?php

namespace App\Filament\Resources\Organizations\RelationManagers;

use App\Enums\OrganizationRole;
use App\Enums\SeatStatus;
use App\Exceptions\Organizations\SeatConflictException;
use App\Models\Organization;
use App\Models\OrganizationMember;
use App\Services\Organizations\SeatService;
use App\Support\AdminIcon;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Resources\RelationManagers\RelationManager;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Auth;

class MembersRelationManager extends RelationManager
{
    protected static string $relationship = 'members';

    public static function getTitle(Model $ownerRecord, string $pageClass): string
    {
        return __('organization.console.members.title');
    }

    public function table(Table $table): Table
    {
        return $table
            ->recordTitleAttribute('id')
            ->modifyQueryUsing(fn (Builder $query): Builder => $query->with('user:id,name,email'))
            ->columns([
                TextColumn::make('user.name')
                    ->label(AdminIcon::label('heroicon-o-user', __('admin.fields.name')))
                    ->searchable(),
                TextColumn::make('user.email')
                    ->label(AdminIcon::label('heroicon-o-envelope', __('admin.fields.email')))
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('role')
                    ->label(AdminIcon::label('heroicon-o-identification', __('organization.console.members.role')))
                    ->formatStateUsing(fn (mixed $state): string => __('organization.roles.'.OrganizationRole::normalize($state)->value))
                    ->badge(),
                TextColumn::make('seat_status')
                    ->label(AdminIcon::label('heroicon-o-flag', __('organization.console.members.status')))
                    ->state(fn (OrganizationMember $record): SeatStatus => $record->awaitsResume() ? SeatStatus::Suspended : SeatStatus::normalize($record->seat_status))
                    ->formatStateUsing(fn (mixed $state): string => __('organization.seat_statuses.'.SeatStatus::normalize($state)->value))
                    ->badge()
                    ->color(fn (mixed $state): string => match (SeatStatus::normalize($state)) {
                        SeatStatus::Active => 'success',
                        SeatStatus::PendingPersonalExpiry => 'info',
                        SeatStatus::Suspended => 'warning',
                        SeatStatus::Removed => 'gray',
                    }),
                TextColumn::make('seat_activated_at')
                    ->label(AdminIcon::label('heroicon-o-calendar', __('organization.console.members.joined')))
                    ->dateTime('d.m.Y')
                    ->toggleable(),
            ])
            ->recordActions([
                Action::make('suspendSeat')
                    ->label(__('organization.console.members.suspend'))
                    ->icon('heroicon-o-pause-circle')
                    ->requiresConfirmation()
                    ->authorize(fn (): bool => $this->canManageSeats())
                    ->visible(fn (OrganizationMember $record): bool => $record->hasLiveSeat())
                    ->action(function (OrganizationMember $record): void {
                        app(SeatService::class)->suspend($record);
                        Notification::make()->success()->title(__('organization.flash.member_updated'))->send();
                    }),
                Action::make('resumeSeat')
                    ->label(__('organization.console.members.resume'))
                    ->icon('heroicon-o-play-circle')
                    ->requiresConfirmation()
                    ->authorize(fn (): bool => $this->canManageSeats())
                    ->visible(fn (OrganizationMember $record): bool => $record->awaitsResume())
                    ->action(function (OrganizationMember $record): void {
                        try {
                            app(SeatService::class)->resume($record);
                        } catch (SeatConflictException $exception) {
                            Notification::make()->danger()->title($exception->translatedMessage())->send();

                            return;
                        }

                        Notification::make()->success()->title(__('organization.flash.member_updated'))->send();
                    }),
                Action::make('releaseSeat')
                    ->label(__('organization.console.members.remove'))
                    ->icon('heroicon-o-user-minus')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->authorize(fn (): bool => $this->canManageSeats())
                    ->visible(fn (OrganizationMember $record): bool => $record->hasConsoleAccess() || $record->expiredWhileSuspended())
                    ->action(function (OrganizationMember $record): void {
                        app(SeatService::class)->release($record, OrganizationMember::RELEASE_ADMIN_REMOVED);
                        Notification::make()->success()->title(__('organization.flash.member_removed'))->send();
                    }),
            ])
            ->emptyStateHeading(__('admin.organizations.members_empty'))
            ->defaultSort('id');
    }

    /**
     * Reading a school is `payments.view`; moving its paid seats is not. Without this
     * the read-only billing role could suspend or release a teacher from here, while
     * the same operation on the resource itself is gated on `manageLicence`.
     */
    private function canManageSeats(): bool
    {
        $organization = $this->getOwnerRecord();

        return $organization instanceof Organization
            && Auth::user()?->can('manageLicence', $organization) === true;
    }
}
