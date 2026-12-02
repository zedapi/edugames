<?php

use App\Filament\Resources\Withdrawals\Pages\ListWithdrawals;
use App\Models\Payment;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\Billing\WithdrawalManagementService;
use Database\Seeders\RolesAndPermissionsSeeder;
use Filament\Actions\Testing\TestAction;
use Filament\Facades\Filament;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Livewire\Livewire;

uses(RefreshDatabase::class);

function trashedWithdrawal(User $requester, string $status): Withdrawal
{
    Payment::query()->create([
        'public_id' => 'PAY-WDR-COVER-'.uniqid(),
        'user_id' => $requester->getKey(),
        'amount_minor' => 1_000_000,
        'currency' => 'UZS',
        'status' => 'paid',
    ]);

    $withdrawal = Withdrawal::query()->create([
        'public_id' => (string) Str::ulid(),
        'requested_by_id' => $requester->getKey(),
        'amount_minor' => 450_000,
        'currency' => 'UZS',
        'status' => $status,
        'destination_type' => Withdrawal::DESTINATION_BANK_CARD,
        'destination_label' => 'Corporate card',
    ]);

    $withdrawal->delete();

    return $withdrawal;
}

beforeEach(function (): void {
    config()->set('edugames.payments.settlement.no_fee_codes', ['', 'manual_test']);
    $this->seed(RolesAndPermissionsSeeder::class);

    $this->admin = User::factory()->create();
    $this->admin->assignRole(config('admin.roles.superadmin'));

    $this->actingAs($this->admin, 'admin');
    Filament::setCurrentPanel('admin');
});

it('restores a trashed withdrawal from the admin table', function (): void {
    $withdrawal = trashedWithdrawal($this->admin, Withdrawal::STATUS_PENDING);

    Livewire::test(ListWithdrawals::class)
        ->filterTable('trashed', true)
        ->callAction(TestAction::make('restore')->table($withdrawal));

    expect(Withdrawal::query()->whereKey($withdrawal->getKey())->exists())->toBeTrue();
});

it('clears the delete provenance and writes an audit log when restoring', function (): void {
    $withdrawal = trashedWithdrawal($this->admin, Withdrawal::STATUS_PENDING);
    $withdrawal->forceFill([
        'deleted_by_id' => $this->admin->getKey(),
        'deleted_reason' => 'Duplicate request',
    ])->save();

    $adminId = $this->admin->getKey();

    Log::spy();

    Livewire::test(ListWithdrawals::class)
        ->filterTable('trashed', true)
        ->callAction(TestAction::make('restore')->table($withdrawal));

    $restored = Withdrawal::query()->whereKey($withdrawal->getKey())->firstOrFail();

    expect($restored->deleted_by_id)->toBeNull()
        ->and($restored->deleted_reason)->toBeNull();

    Log::shouldHaveReceived('info')
        ->once()
        ->with('billing.withdrawal.restored', Mockery::on(fn (array $context): bool => (int) $context['withdrawal_id'] === $withdrawal->getKey()
            && (int) $context['actor_id'] === $adminId
            && $context['status'] === Withdrawal::STATUS_PENDING));
});

it('refuses to restore a trashed withdrawal that no longer fits the available balance', function (): void {
    Payment::query()->create([
        'public_id' => 'PAY-WDR-RESTORE-'.uniqid(),
        'user_id' => $this->admin->getKey(),
        'amount_minor' => 1_000_000,
        'currency' => 'UZS',
        'status' => 'paid',
    ]);

    $service = app(WithdrawalManagementService::class);
    $payload = [
        'amount_minor' => '10000',
        'status' => Withdrawal::STATUS_PENDING,
        'destination_type' => Withdrawal::DESTINATION_BANK_CARD,
        'destination_label' => 'Corporate card',
    ];

    $first = $service->create($this->admin, $payload);
    $service->delete($first, $this->admin, 'freed for another payout');
    $service->create($this->admin, $payload);

    expect(fn () => $service->restore($first, $this->admin))->toThrow(ValidationException::class)
        ->and(Withdrawal::withTrashed()->whereKey($first->getKey())->first()?->trashed())->toBeTrue()
        ->and($service->availableBalance())->toBe(0);
});

it('refuses to restore a trashed withdrawal that was already paid', function (): void {
    $withdrawal = trashedWithdrawal($this->admin, Withdrawal::STATUS_PAID);

    expect(Gate::forUser($this->admin)->allows('restore', $withdrawal))->toBeFalse();

    Livewire::test(ListWithdrawals::class)
        ->filterTable('trashed', true)
        ->assertActionHidden(TestAction::make('restore')->table($withdrawal));

    expect(Withdrawal::query()->whereKey($withdrawal->getKey())->exists())->toBeFalse();
});
