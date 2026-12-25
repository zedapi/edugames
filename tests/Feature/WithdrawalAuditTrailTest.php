<?php

use App\Models\AdminAuditLog;
use App\Models\Payment;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\Billing\WithdrawalManagementService;
use Illuminate\Foundation\Testing\RefreshDatabase;

uses(RefreshDatabase::class);

beforeEach(function (): void {
    config()->set('edugames.payments.settlement.no_fee_codes', ['', 'manual_test']);

    $this->administrator = User::factory()->create();
    $this->withdrawals = app(WithdrawalManagementService::class);

    Payment::query()->create([
        'public_id' => 'PAY-WDR-AUDIT-000000000001',
        'user_id' => $this->administrator->getKey(),
        'amount_minor' => 5_000_000,
        'currency' => 'UZS',
        'status' => 'paid',
    ]);
});

function auditedWithdrawal(): Withdrawal
{
    return test()->withdrawals->create(test()->administrator, [
        'amount_minor' => '1000',
        'status' => Withdrawal::STATUS_PENDING,
        'destination_type' => Withdrawal::DESTINATION_BANK_CARD,
        'destination_label' => 'Corporate card 8600 1234 5678 9012',
        'reference' => 'WDR-REF-001',
        'note' => 'December payout',
    ]);
}

function withdrawalAudit(string $action): AdminAuditLog
{
    return AdminAuditLog::query()->where('action', $action)->sole();
}

it('records a created withdrawal with its values', function (): void {
    $withdrawal = auditedWithdrawal();
    $audit = withdrawalAudit('withdrawal.created');

    expect($audit->actor_user_id)->toBe($this->administrator->getKey())
        ->and($audit->before)->toBe([])
        ->and($audit->after)->toBe([
            'amount_minor' => 100_000,
            'currency' => 'UZS',
            'status' => 'pending',
            'destination_type' => 'bank_card',
            'destination_label' => 'Corporate card ****9012',
            'reference' => 'WDR-REF-001',
            'note' => 'December payout',
            'processed_at' => null,
            'deleted_reason' => null,
            'deleted_at' => null,
        ])
        ->and($audit->context)->toBe([
            'withdrawal_id' => $withdrawal->getKey(),
            'withdrawal_public_id' => $withdrawal->public_id,
        ]);
});

it('records an updated withdrawal with both sets of values', function (): void {
    $withdrawal = auditedWithdrawal();
    $this->withdrawals->update($withdrawal, $this->administrator, [
        'amount_minor' => '2500',
        'status' => Withdrawal::STATUS_PROCESSING,
        'reference' => 'WDR-REF-002',
    ]);

    $audit = withdrawalAudit('withdrawal.updated');

    expect($audit->actor_user_id)->toBe($this->administrator->getKey())
        ->and($audit->before)->toMatchArray(['amount_minor' => 100_000, 'status' => 'pending', 'reference' => 'WDR-REF-001', 'note' => 'December payout'])
        ->and($audit->after)->toMatchArray(['amount_minor' => 250_000, 'status' => 'processing', 'reference' => 'WDR-REF-002', 'note' => null]);
});

it('records a deleted withdrawal with the reason', function (): void {
    $withdrawal = auditedWithdrawal();
    $this->withdrawals->delete($withdrawal, $this->administrator, 'Duplicate request');

    $audit = withdrawalAudit('withdrawal.deleted');

    expect($audit->actor_user_id)->toBe($this->administrator->getKey())
        ->and($audit->before)->toMatchArray(['amount_minor' => 100_000, 'status' => 'pending', 'deleted_reason' => null, 'deleted_at' => null])
        ->and($audit->after)->toMatchArray(['amount_minor' => 100_000, 'deleted_reason' => 'Duplicate request'])
        ->and($audit->after['deleted_at'])->not->toBeNull();
});

it('records a restored withdrawal with the cleared reason', function (): void {
    $withdrawal = auditedWithdrawal();
    $this->withdrawals->delete($withdrawal, $this->administrator, 'Duplicate request');
    $this->withdrawals->restore($withdrawal, $this->administrator);

    $audit = withdrawalAudit('withdrawal.restored');

    expect($audit->actor_user_id)->toBe($this->administrator->getKey())
        ->and($audit->before)->toMatchArray(['amount_minor' => 100_000, 'deleted_reason' => 'Duplicate request'])
        ->and($audit->before['deleted_at'])->not->toBeNull()
        ->and($audit->after)->toMatchArray(['amount_minor' => 100_000, 'deleted_reason' => null, 'deleted_at' => null]);
});

it('keeps the withdrawal unchanged when its audit row cannot be written', function (string $action): void {
    $withdrawal = auditedWithdrawal();

    if ($action === 'restore') {
        $this->withdrawals->delete($withdrawal, $this->administrator);
    }

    $rows = fn (): array => Withdrawal::withTrashed()->orderBy('id')->get()->map->getAttributes()->all();
    $stored = $rows();

    AdminAuditLog::creating(fn () => throw new RuntimeException('audit store unavailable'));

    expect(fn () => match ($action) {
        'create' => auditedWithdrawal(),
        'update' => $this->withdrawals->update($withdrawal, $this->administrator, ['amount_minor' => '2500']),
        'delete' => $this->withdrawals->delete($withdrawal, $this->administrator),
        'restore' => $this->withdrawals->restore($withdrawal, $this->administrator),
    })->toThrow(RuntimeException::class, 'audit store unavailable');

    expect($rows())->toBe($stored);
})->with(['create', 'update', 'delete', 'restore']);
