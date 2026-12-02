<?php

namespace App\Filament\Resources\Withdrawals\Pages;

use App\Filament\Resources\Withdrawals\WithdrawalResource;
use App\Models\Withdrawal;
use App\Services\Billing\WithdrawalManagementService;
use Filament\Actions\Action;
use Filament\Forms\Components\Textarea;
use Filament\Resources\Pages\EditRecord;

class EditWithdrawal extends EditRecord
{
    protected static string $resource = WithdrawalResource::class;

    protected function getHeaderActions(): array
    {
        return [
            Action::make('delete')
                ->label(__('admin.withdrawals.delete_action'))
                ->icon('heroicon-o-trash')
                ->color('danger')
                ->authorize(fn (): bool => auth()->user()?->can('delete', $this->record) ?? false)
                ->visible(fn (): bool => $this->record->status !== Withdrawal::STATUS_PAID)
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
                ->action(function (array $data): void {
                    app(WithdrawalManagementService::class)->delete(
                        $this->record,
                        auth()->user(),
                        $data['delete_reason'] ?? null,
                    );

                    $this->redirect(static::getResource()::getUrl('index'));
                }),
        ];
    }

    protected function handleRecordUpdate($record, array $data): Withdrawal
    {
        return app(WithdrawalManagementService::class)->update($record, auth()->user(), $data);
    }
}
