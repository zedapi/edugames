<?php

namespace App\Filament\Resources\Withdrawals\Pages;

use App\Filament\Resources\Withdrawals\WithdrawalResource;
use App\Models\Withdrawal;
use App\Services\Billing\WithdrawalManagementService;
use Filament\Resources\Pages\CreateRecord;

class CreateWithdrawal extends CreateRecord
{
    protected static string $resource = WithdrawalResource::class;

    protected function handleRecordCreation(array $data): Withdrawal
    {
        return app(WithdrawalManagementService::class)->create(auth()->user(), $data);
    }
}
