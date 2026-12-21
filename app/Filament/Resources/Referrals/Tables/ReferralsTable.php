<?php

namespace App\Filament\Resources\Referrals\Tables;

use App\Models\Referral;
use App\Support\AdminIcon;
use Filament\Actions\Action;
use Filament\Notifications\Notification;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Table;

class ReferralsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('referrer.name')
                    ->label(AdminIcon::label('heroicon-o-user', __('admin.referrals.referrer')))
                    ->searchable()
                    ->sortable(),
                TextColumn::make('invitee.name')
                    ->label(AdminIcon::label('heroicon-o-user-plus', __('admin.referrals.invitee')))
                    ->searchable(),
                TextColumn::make('code')
                    ->label(AdminIcon::label('heroicon-o-ticket', __('admin.fields.code')))
                    ->badge()
                    ->searchable(),
                TextColumn::make('status')
                    ->label(AdminIcon::label('heroicon-o-flag', __('admin.fields.status')))
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => __('admin.referrals.status.'.($state ?: 'pending')))
                    ->color(fn (?string $state): string => match ($state) {
                        Referral::STATUS_QUALIFIED => 'success',
                        Referral::STATUS_PENDING => 'warning',
                        default => 'danger',
                    }),
                TextColumn::make('rejected_reason')
                    ->label(AdminIcon::label('heroicon-o-information-circle', __('admin.referrals.reason')))
                    ->formatStateUsing(fn (?string $state): string => $state ? __('admin.referrals.reasons.'.$state) : '—')
                    ->toggleable(),
                TextColumn::make('qualified_at')
                    ->label(AdminIcon::label('heroicon-o-calendar', __('admin.referrals.qualified_at')))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(),
                TextColumn::make('created_at')
                    ->label(AdminIcon::label('heroicon-o-clock', __('admin.fields.created_at')))
                    ->dateTime()
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->filters([
                SelectFilter::make('status')
                    ->label(__('admin.fields.status'))
                    ->options(fn (): array => collect([
                        Referral::STATUS_PENDING,
                        Referral::STATUS_QUALIFIED,
                        Referral::STATUS_REJECTED,
                        Referral::STATUS_VOIDED,
                    ])->mapWithKeys(fn (string $status): array => [
                        $status => __('admin.referrals.status.'.$status),
                    ])->all()),
            ])
            ->recordActions([
                /**
                 * Voiding stops future credit for this invite; it never claws back a grant
                 * already made, which is why there is no "unvoid" beside it.
                 */
                Action::make('void')
                    ->label(__('admin.referrals.void'))
                    ->icon('heroicon-o-x-circle')
                    ->color('danger')
                    ->requiresConfirmation()
                    ->visible(fn (Referral $record): bool => in_array(
                        $record->status,
                        [Referral::STATUS_PENDING, Referral::STATUS_QUALIFIED],
                        true,
                    ))
                    ->action(function (Referral $record): void {
                        $record->forceFill([
                            'status' => Referral::STATUS_VOIDED,
                            'voided_at' => now(),
                            'voided_by_admin_id' => auth()->id(),
                        ])->save();

                        Notification::make()
                            ->title(__('admin.referrals.voided'))
                            ->success()
                            ->send();
                    }),
            ])
            ->defaultSort('id', 'desc');
    }
}
