<?php

namespace App\Filament\Resources\Withdrawals\Tables;

use App\Models\Withdrawal;
use App\Services\Billing\WithdrawalManagementService;
use App\Support\AdminIcon;
use App\Support\Money;
use Filament\Actions\Action;
use Filament\Actions\EditAction;
use Filament\Actions\RestoreAction;
use Filament\Forms\Components\DatePicker;
use Filament\Forms\Components\Textarea;
use Filament\Tables\Columns\TextColumn;
use Filament\Tables\Filters\Filter;
use Filament\Tables\Filters\SelectFilter;
use Filament\Tables\Filters\TrashedFilter;
use Filament\Tables\Table;
use Illuminate\Database\Eloquent\Builder;

class WithdrawalsTable
{
    public static function configure(Table $table): Table
    {
        return $table
            ->columns([
                TextColumn::make('public_id')
                    ->label(AdminIcon::label('heroicon-o-hashtag', __('admin.fields.code')))
                    ->icon('heroicon-o-hashtag')
                    ->formatStateUsing(fn (Withdrawal $record): string => $record->displayReference())
                    ->copyable()
                    ->searchable(),
                TextColumn::make('amount_minor')
                    ->label(AdminIcon::label('heroicon-o-banknotes', __('billing.amount')))
                    ->icon('heroicon-o-banknotes')
                    ->formatStateUsing(fn (mixed $state, Withdrawal $record): string => Money::format((int) $state, (string) ($record->currency ?: 'UZS')))
                    ->sortable(),
                TextColumn::make('status')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('admin.fields.status')))
                    ->icon('heroicon-o-check-circle')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => __('admin.withdrawals.statuses.'.($state ?: Withdrawal::STATUS_PENDING)))
                    ->color(fn (?string $state, Withdrawal $record): string => $record->requires_review ? 'danger' : self::statusColor($state))
                    ->sortable(),
                TextColumn::make('requires_review')
                    ->label(AdminIcon::label('heroicon-o-exclamation-triangle', __('admin.withdrawals.review_status')))
                    ->state(fn (Withdrawal $record): ?string => $record->requires_review ? __('admin.withdrawals.requires_review') : null)
                    ->badge()
                    ->color('danger')
                    ->placeholder('-'),
                TextColumn::make('destination_type')
                    ->label(AdminIcon::label('heroicon-o-map-pin', __('admin.fields.destination_type')))
                    ->icon('heroicon-o-map-pin')
                    ->badge()
                    ->formatStateUsing(fn (?string $state): string => __('admin.withdrawals.destination_types.'.($state ?: Withdrawal::DESTINATION_OTHER)))
                    ->color('gray'),
                TextColumn::make('destination_label')
                    ->label(AdminIcon::label('heroicon-o-map-pin', __('admin.fields.destination')))
                    ->searchable()
                    ->wrap(),
                TextColumn::make('reference')
                    ->label(AdminIcon::label('heroicon-o-hashtag', __('admin.fields.reference')))
                    ->copyable()
                    ->placeholder('-')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('requestedBy.name')
                    ->label(AdminIcon::label('heroicon-o-user-circle', __('admin.fields.requested_by')))
                    ->placeholder('-')
                    ->searchable()
                    ->toggleable(),
                TextColumn::make('reviewedBy.name')
                    ->label(AdminIcon::label('heroicon-o-shield-check', __('admin.fields.reviewed_by')))
                    ->placeholder('-')
                    ->searchable()
                    ->toggleable(isToggledHiddenByDefault: true),
                TextColumn::make('processed_at')
                    ->label(AdminIcon::label('heroicon-o-clock', __('admin.fields.processed_at')))
                    ->dateTime('d.m.Y H:i')
                    ->placeholder('-')
                    ->sortable(),
                TextColumn::make('created_at')
                    ->label(AdminIcon::label('heroicon-o-calendar-days', __('admin.fields.created_at')))
                    ->dateTime('d.m.Y H:i')
                    ->sortable(),
                TextColumn::make('deleted_at')
                    ->label(AdminIcon::label('heroicon-o-trash', __('admin.fields.deleted_at')))
                    ->dateTime('d.m.Y H:i')
                    ->sortable()
                    ->toggleable(isToggledHiddenByDefault: true),
            ])
            ->defaultSort('created_at', 'desc')
            ->striped()
            ->stackedOnMobile()
            ->paginationPageOptions([10, 25, 50])
            ->filters([
                SelectFilter::make('status')
                    ->label(AdminIcon::label('heroicon-o-check-circle', __('admin.fields.status')))
                    ->options(collect(Withdrawal::statuses())
                        ->mapWithKeys(fn (string $status): array => [$status => __('admin.withdrawals.statuses.'.$status)])
                        ->all()),
                SelectFilter::make('destination_type')
                    ->label(AdminIcon::label('heroicon-o-map-pin', __('admin.fields.destination_type')))
                    ->options(collect(Withdrawal::destinationTypes())
                        ->mapWithKeys(fn (string $type): array => [$type => __('admin.withdrawals.destination_types.'.$type)])
                        ->all()),
                Filter::make('requires_review')
                    ->label(AdminIcon::label('heroicon-o-exclamation-triangle', __('admin.withdrawals.requires_review')))
                    ->query(fn (Builder $query): Builder => $query->where('requires_review', true)),
                Filter::make('created_at')
                    ->label(AdminIcon::label('heroicon-o-calendar-days', __('admin.fields.created_at')))
                    ->form([
                        DatePicker::make('from')
                            ->label(__('admin.payments.date_from'))
                            ->prefixIcon('heroicon-o-calendar-days')
                            ->native(false),
                        DatePicker::make('until')
                            ->label(__('admin.payments.date_until'))
                            ->prefixIcon('heroicon-o-calendar-days')
                            ->native(false),
                    ])
                    ->query(function (Builder $query, array $data): Builder {
                        return $query
                            ->when(
                                filled($data['from'] ?? null),
                                fn (Builder $query): Builder => $query->whereDate('created_at', '>=', $data['from']),
                            )
                            ->when(
                                filled($data['until'] ?? null),
                                fn (Builder $query): Builder => $query->whereDate('created_at', '<=', $data['until']),
                            );
                    }),
                TrashedFilter::make(),
            ])
            ->recordActions([
                EditAction::make()
                    ->icon('heroicon-o-pencil-square')
                    ->hidden(fn (Withdrawal $record): bool => $record->trashed()),
                Action::make('delete')
                    ->label(__('admin.withdrawals.delete_action'))
                    ->icon('heroicon-o-trash')
                    ->color('danger')
                    ->authorize(fn (Withdrawal $record): bool => auth()->user()?->can('delete', $record) ?? false)
                    ->visible(fn (Withdrawal $record): bool => (! $record->trashed()) && $record->status !== Withdrawal::STATUS_PAID)
                    ->requiresConfirmation()
                    ->modalSubmitActionLabel(__('admin.withdrawals.delete_action'))
                    ->modalCancelActionLabel(__('admin.actions.cancel'))
                    ->form([
                        Textarea::make('delete_reason')
                            ->label(__('admin.withdrawals.delete_reason'))
                            ->helperText(__('admin.withdrawals.delete_reason_help'))
                            ->rows(4)
                            ->maxLength(1000),
                    ])
                    ->action(function (Withdrawal $record, array $data): void {
                        app(WithdrawalManagementService::class)->delete(
                            $record,
                            auth()->user(),
                            $data['delete_reason'] ?? null,
                        );
                    }),
                RestoreAction::make()
                    ->icon('heroicon-o-arrow-uturn-left')
                    ->using(fn (Withdrawal $record): Withdrawal => app(WithdrawalManagementService::class)->restore(
                        $record,
                        auth()->user(),
                    )),
            ])
            ->toolbarActions([])
            ->emptyStateHeading(__('admin.withdrawals.empty'))
            ->emptyStateDescription(__('admin.withdrawals.empty_description'))
            ->emptyStateIcon('heroicon-o-arrow-trending-down');
    }

    private static function statusColor(?string $status): string
    {
        return match ($status) {
            Withdrawal::STATUS_PAID => 'success',
            Withdrawal::STATUS_PROCESSING => 'info',
            Withdrawal::STATUS_PENDING => 'warning',
            Withdrawal::STATUS_CANCELLED => 'gray',
            default => 'gray',
        };
    }
}
