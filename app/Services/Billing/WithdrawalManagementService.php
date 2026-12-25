<?php

namespace App\Services\Billing;

use App\Models\Payment;
use App\Models\User;
use App\Models\Withdrawal;
use App\Services\Admin\AdminAuditLogService;
use App\Support\Money;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class WithdrawalManagementService
{
    public function __construct(
        private readonly AdminAuditLogService $audit,
    ) {}

    public function availableBalance(?Withdrawal $ignore = null): int
    {
        return $this->balanceSnapshot($ignore)['withdrawable_minor'];
    }

    public function formatMoney(int|float|string|null $amount): string
    {
        return Money::format(Money::toMinor($amount));
    }

    public function create(User $actor, array $data): Withdrawal
    {
        $payload = $this->normalizePayload($data);

        return DB::transaction(function () use ($actor, $payload): Withdrawal {
            if (Withdrawal::affectsBalance($payload['status'])) {
                $this->assertAvailableBalance($payload['amount_minor'], lock: true);
            }

            $withdrawal = Withdrawal::query()->create([
                'public_id' => (string) Str::ulid(),
                'amount_minor' => $payload['amount_minor'],
                'currency' => $payload['currency'],
                'status' => $payload['status'],
                'destination_type' => $payload['destination_type'],
                'destination_label' => $payload['destination_label'],
                'reference' => $payload['reference'],
                'note' => $payload['note'],
                'requested_by_id' => $actor->getKey(),
                'reviewed_by_id' => null,
                'processed_at' => $payload['processed_at'],
            ]);

            $this->recordAudit('created', $withdrawal, $actor);

            Log::info('billing.withdrawal.created', [
                'withdrawal_id' => $withdrawal->getKey(),
                'withdrawal_public_id' => $withdrawal->public_id,
                'status' => $withdrawal->status,
                'amount_minor' => (int) $withdrawal->amount_minor,
                'actor_id' => $actor->getKey(),
            ]);

            return $withdrawal->fresh($this->relations()) ?? $withdrawal;
        });
    }

    public function update(Withdrawal $withdrawal, User $actor, array $data): Withdrawal
    {
        return DB::transaction(function () use ($withdrawal, $actor, $data): Withdrawal {
            // Re-read the row under a lock: the caller's model can be stale, and the
            // paid-state immutability check must run against the current committed state.
            $withdrawal = $this->lockedWithdrawal($withdrawal);
            $payload = $this->normalizePayload($data, $withdrawal);

            if ($withdrawal->status === Withdrawal::STATUS_PAID) {
                $this->assertPaidRecordIsLocked($withdrawal, $payload);
            } elseif (Withdrawal::affectsBalance($payload['status'])) {
                $this->assertAvailableBalance($payload['amount_minor'], $withdrawal, lock: true);
            }

            $before = $this->auditValues($withdrawal);

            $withdrawal->forceFill([
                'amount_minor' => $payload['amount_minor'],
                'currency' => $payload['currency'],
                'status' => $payload['status'],
                'destination_type' => $payload['destination_type'],
                'destination_label' => $payload['destination_label'],
                'reference' => $payload['reference'],
                'note' => $payload['note'],
                'reviewed_by_id' => $actor->getKey(),
                'processed_at' => $payload['processed_at'],
            ])->save();

            $this->recordAudit('updated', $withdrawal, $actor, $before);

            Log::info('billing.withdrawal.updated', [
                'withdrawal_id' => $withdrawal->getKey(),
                'withdrawal_public_id' => $withdrawal->public_id,
                'status' => $withdrawal->status,
                'amount_minor' => (int) $withdrawal->amount_minor,
                'actor_id' => $actor->getKey(),
            ]);

            return $withdrawal->fresh($this->relations()) ?? $withdrawal;
        });
    }

    public function delete(Withdrawal $withdrawal, User $actor, ?string $reason = null): void
    {
        DB::transaction(function () use ($withdrawal, $actor, $reason): void {
            $withdrawal = $this->lockedWithdrawal($withdrawal);

            if ($withdrawal->status === Withdrawal::STATUS_PAID) {
                throw ValidationException::withMessages([
                    'status' => __('admin.withdrawals.errors.delete_paid_blocked'),
                ]);
            }

            $before = $this->auditValues($withdrawal);

            $withdrawal->forceFill([
                'deleted_by_id' => $actor->getKey(),
                'deleted_reason' => blank($reason) ? null : trim((string) $reason),
            ])->save();

            $withdrawal->delete();

            $this->recordAudit('deleted', $withdrawal, $actor, $before);

            Log::info('billing.withdrawal.deleted', [
                'withdrawal_id' => $withdrawal->getKey(),
                'withdrawal_public_id' => $withdrawal->public_id,
                'status' => $withdrawal->status,
                'amount_minor' => (int) $withdrawal->amount_minor,
                'actor_id' => $actor->getKey(),
            ]);
        });
    }

    public function restore(Withdrawal $withdrawal, User $actor): Withdrawal
    {
        return DB::transaction(function () use ($withdrawal, $actor): Withdrawal {
            $withdrawal = $this->lockedWithdrawal($withdrawal, withTrashed: true);

            if (Withdrawal::affectsBalance($withdrawal->status)) {
                $this->assertAvailableBalance((int) $withdrawal->amount_minor, lock: true);
            }

            $before = $this->auditValues($withdrawal);

            $withdrawal->forceFill([
                'deleted_by_id' => null,
                'deleted_reason' => null,
            ])->save();

            $withdrawal->restore();

            $this->recordAudit('restored', $withdrawal, $actor, $before);

            Log::info('billing.withdrawal.restored', [
                'withdrawal_id' => $withdrawal->getKey(),
                'withdrawal_public_id' => $withdrawal->public_id,
                'status' => $withdrawal->status,
                'amount_minor' => (int) $withdrawal->amount_minor,
                'actor_id' => $actor->getKey(),
            ]);

            return $withdrawal->fresh($this->relations()) ?? $withdrawal;
        });
    }

    /**
     * @param  array<string, mixed>  $before
     */
    private function recordAudit(string $event, Withdrawal $withdrawal, User $actor, array $before = []): void
    {
        $this->audit->record(
            $actor,
            null,
            'withdrawal.'.$event,
            __('admin.audit.summaries.withdrawal_'.$event),
            before: $before,
            after: $this->auditValues($withdrawal),
            context: [
                'withdrawal_id' => $withdrawal->getKey(),
                'withdrawal_public_id' => $withdrawal->public_id,
            ],
        );
    }

    /**
     * @return array<string, mixed>
     */
    private function auditValues(Withdrawal $withdrawal): array
    {
        return [
            'amount_minor' => (int) $withdrawal->amount_minor,
            'currency' => $withdrawal->currency,
            'status' => $withdrawal->status,
            'destination_type' => $withdrawal->destination_type,
            'destination_label' => $this->maskAccountNumbers($withdrawal->destination_label),
            'reference' => $withdrawal->reference,
            'note' => $this->maskAccountNumbers($withdrawal->note),
            'processed_at' => $withdrawal->processed_at,
            'deleted_reason' => $withdrawal->deleted_reason,
            'deleted_at' => $withdrawal->deleted_at,
        ];
    }

    private function maskAccountNumbers(?string $text): ?string
    {
        return $text === null ? null : preg_replace('/\d(?:[ -]?\d){10,}(?=(?:[ -]?\d){4})[ -]?/', '****', $text);
    }

    private function lockedWithdrawal(Withdrawal $withdrawal, bool $withTrashed = false): Withdrawal
    {
        $query = Withdrawal::query();

        if ($withTrashed) {
            $query->withTrashed();
        }

        return $query
            ->whereKey($withdrawal->getKey())
            ->lockForUpdate()
            ->firstOrFail();
    }

    private function normalizePayload(array $data, ?Withdrawal $withdrawal = null): array
    {
        $currentStatus = $withdrawal ? $withdrawal->status : Withdrawal::STATUS_PENDING;
        $currentDestinationType = $withdrawal ? $withdrawal->destination_type : Withdrawal::DESTINATION_BANK_CARD;
        $currentDestinationLabel = $withdrawal ? $withdrawal->destination_label : '';
        $currentAmountMinor = $withdrawal ? (int) $withdrawal->amount_minor : 0;
        $currentProcessedAt = $withdrawal ? $withdrawal->processed_at : now();
        $status = $this->normalizeStatus($data['status'] ?? $currentStatus);
        $destinationType = $this->normalizeDestinationType($data['destination_type'] ?? $currentDestinationType);
        $destinationLabel = trim((string) ($data['destination_label'] ?? $currentDestinationLabel));

        if ($destinationLabel === '') {
            throw ValidationException::withMessages([
                'destination_label' => __('validation.required', ['attribute' => __('admin.fields.destination')]),
            ]);
        }

        return [
            'amount_minor' => $this->normalizeAmount($data['amount_minor'] ?? $currentAmountMinor),
            'currency' => 'UZS',
            'status' => $status,
            'destination_type' => $destinationType,
            'destination_label' => Str::limit($destinationLabel, 255, ''),
            'reference' => blank($data['reference'] ?? null) ? null : Str::limit(trim((string) $data['reference']), 120, ''),
            'note' => blank($data['note'] ?? null) ? null : trim((string) $data['note']),
            'processed_at' => $status === Withdrawal::STATUS_PAID
                ? $this->normalizeDateTime($data['processed_at'] ?? $currentProcessedAt)
                : null,
        ];
    }

    private function normalizeAmount(mixed $amount): int
    {
        $normalized = Money::toMinor($amount);

        if ($normalized <= 0) {
            throw ValidationException::withMessages([
                'amount_minor' => __('validation.min.numeric', ['attribute' => __('billing.amount'), 'min' => 1]),
            ]);
        }

        return $normalized;
    }

    private function normalizeStatus(mixed $status): string
    {
        $normalized = strtolower(trim((string) $status));

        return in_array($normalized, Withdrawal::statuses(), true)
            ? $normalized
            : Withdrawal::STATUS_PENDING;
    }

    private function normalizeDestinationType(mixed $type): string
    {
        $normalized = strtolower(trim((string) $type));

        return in_array($normalized, Withdrawal::destinationTypes(), true)
            ? $normalized
            : Withdrawal::DESTINATION_OTHER;
    }

    private function normalizeDateTime(mixed $value): Carbon
    {
        return $value instanceof Carbon ? $value : Carbon::parse($value);
    }

    private function assertAvailableBalance(int $amountMinor, ?Withdrawal $ignore = null, bool $lock = false): void
    {
        $availableMinor = $this->balanceSnapshot($ignore, $lock)['withdrawable_minor'];

        if ($amountMinor <= $availableMinor) {
            return;
        }

        throw ValidationException::withMessages([
            'amount_minor' => __('admin.withdrawals.errors.insufficient_balance', [
                'amount' => $this->formatMoney(Money::major($availableMinor)),
            ]),
        ]);
    }

    private function balanceSnapshot(?Withdrawal $ignore = null, bool $lock = false): array
    {
        // `payments` is never locked here: the refund writers take one payment row first and
        // the committed withdrawals last, so a locking aggregate over the paid range from
        // this side is the other half of a deadlock and stalls every capture behind an edit.
        $capturedRevenueMinor = (int) Payment::query()
            ->capturedForWithdrawalBalance()
            ->sum(DB::raw('COALESCE(net_minor, 0)'));

        $refundedRevenueMinor = (int) Payment::query()
            ->refundedForWithdrawalBalance()
            ->withSettledRefunds()
            ->sum(DB::raw(Payment::fullRefundCostSql())) + Payment::settledPartialRefundCostMinor();

        $committedWithdrawalsMinor = (int) Withdrawal::query()
            ->whereIn('status', Withdrawal::committedStatuses())
            ->when($ignore, fn ($query) => $query->where($ignore->getQualifiedKeyName(), '!=', $ignore->getKey()))
            ->when($lock, fn ($query) => $query->lockForUpdate())
            ->sum('amount_minor');

        $netCapturedMinor = max(0, $capturedRevenueMinor - $refundedRevenueMinor);

        return [
            'captured_revenue_minor' => $capturedRevenueMinor,
            'refunded_revenue_minor' => $refundedRevenueMinor,
            'net_captured_minor' => $netCapturedMinor,
            'committed_withdrawals_minor' => $committedWithdrawalsMinor,
            'withdrawable_minor' => max(0, $netCapturedMinor - $committedWithdrawalsMinor),
        ];
    }

    private function assertPaidRecordIsLocked(Withdrawal $withdrawal, array $payload): void
    {
        foreach (['amount_minor', 'status', 'destination_type', 'destination_label'] as $field) {
            if ((string) data_get($withdrawal, $field) !== (string) data_get($payload, $field)) {
                throw ValidationException::withMessages([
                    'status' => __('admin.withdrawals.errors.paid_locked'),
                ]);
            }
        }
    }

    private function relations(): array
    {
        return [
            'requestedBy',
            'reviewedBy',
            'deletedBy',
        ];
    }
}
