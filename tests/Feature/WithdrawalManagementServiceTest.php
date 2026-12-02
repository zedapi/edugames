<?php

use App\Models\Payment;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\Billing\WithdrawalManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Feature\Billing\RowLockQueryLog;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.payments.settlement.no_fee_codes', ['', 'manual_test']);
});

it('stores withdrawals in minor units and tracks available balance from payment revenue', function () {
    $user = User::factory()->create();

    Payment::query()->create([
        'public_id' => 'PAY-WDR-SVC-000000000001',
        'user_id' => $user->getKey(),
        'amount_minor' => 2_900_000,
        'currency' => 'UZS',
        'status' => 'paid',
    ]);

    $service = app(WithdrawalManagementService::class);

    $withdrawal = $service->create($user, [
        'amount_minor' => '2900',
        'status' => Withdrawal::STATUS_PENDING,
        'destination_type' => Withdrawal::DESTINATION_BANK_CARD,
        'destination_label' => 'Primary corporate card',
        'reference' => 'WDR-REF-001',
    ]);

    expect($withdrawal->amount_minor)->toBe(290_000)
        ->and($service->availableBalance())->toBe(2_610_000);
});

function paidBackedWithdrawal(User $user, string $status = Withdrawal::STATUS_PENDING): Withdrawal
{
    Payment::query()->create([
        'public_id' => 'PAY-WDR-RACE-'.uniqid(),
        'user_id' => $user->getKey(),
        'amount_minor' => 5_000_000,
        'currency' => 'UZS',
        'status' => 'paid',
    ]);

    return app(WithdrawalManagementService::class)->create($user, [
        'amount_minor' => '1000',
        'status' => $status,
        'destination_type' => Withdrawal::DESTINATION_BANK_CARD,
        'destination_label' => 'Race card',
    ]);
}

it('rejects an update made through a stale model after the record became paid', function () {
    $admin = User::factory()->create();
    $withdrawal = paidBackedWithdrawal($admin);
    $service = app(WithdrawalManagementService::class);

    // Another admin's request transitions the record to paid...
    $service->update(Withdrawal::query()->findOrFail($withdrawal->getKey()), $admin, [
        'amount_minor' => '1000',
        'status' => Withdrawal::STATUS_PAID,
        'processed_at' => now(),
    ]);

    // ...so this request, still holding the stale pending snapshot, must be refused:
    // the service re-reads the row under a lock and sees the paid state.
    expect(fn () => $service->update($withdrawal, $admin, [
        'amount_minor' => '55',
        'status' => Withdrawal::STATUS_PENDING,
    ]))->toThrow(Illuminate\Validation\ValidationException::class);

    expect($withdrawal->fresh()->status)->toBe(Withdrawal::STATUS_PAID)
        ->and((int) $withdrawal->fresh()->amount_minor)->toBe(100_000);
});

it('rejects a delete made through a stale model after the record became paid', function () {
    $admin = User::factory()->create();
    $withdrawal = paidBackedWithdrawal($admin);
    $service = app(WithdrawalManagementService::class);

    $service->update(Withdrawal::query()->findOrFail($withdrawal->getKey()), $admin, [
        'amount_minor' => '1000',
        'status' => Withdrawal::STATUS_PAID,
        'processed_at' => now(),
    ]);

    expect(fn () => $service->delete($withdrawal, $admin, 'stale delete'))
        ->toThrow(Illuminate\Validation\ValidationException::class);

    expect(Withdrawal::query()->find($withdrawal->getKey()))->not->toBeNull();
});

/**
 * DB-01: the refund writers lock one payment row first and the committed withdrawals
 * last, so a withdrawal edit that locks the `paid` payments range on its way to those
 * same withdrawals is the other half of a deadlock, and its locking aggregate stalls
 * every capture behind an open edit. SQLite holds no row locks; the evidence is the
 * compiled statement under the lock-marking grammar, on every path that reserves balance.
 */
it('never locks payment rows while reserving the balance for a withdrawal', function (string $path): void {
    $admin = User::factory()->create();
    $service = app(WithdrawalManagementService::class);
    $withdrawal = paidBackedWithdrawal($admin);

    if ($path === 'restore') {
        $service->delete($withdrawal, $admin);
    }

    $run = match ($path) {
        'create' => fn () => $service->create($admin, [
            'amount_minor' => '10',
            'status' => Withdrawal::STATUS_PENDING,
            'destination_type' => Withdrawal::DESTINATION_BANK_CARD,
            'destination_label' => 'Second card',
        ]),
        'update' => fn () => $service->update($withdrawal, $admin, [
            'amount_minor' => '900',
            'status' => Withdrawal::STATUS_PENDING,
        ]),
        'restore' => fn () => $service->restore($withdrawal, $admin),
    };

    $locked = RowLockQueryLog::locked(RowLockQueryLog::capture($run));

    expect(array_values(array_filter($locked, fn (string $sql): bool => str_contains($sql, 'from "payments"'))))->toBe([])
        ->and(array_filter($locked, fn (string $sql): bool => str_contains($sql, 'from "withdrawals"')))->not->toBe([]);

    // Losing the lock does not lose the rule: an edit past the balance is still refused.
    expect(fn () => $service->update($withdrawal->fresh() ?? $withdrawal, $admin, [
        'amount_minor' => '999999',
        'status' => Withdrawal::STATUS_PENDING,
    ]))->toThrow(Illuminate\Validation\ValidationException::class);
})->with(['create', 'update', 'restore']);
