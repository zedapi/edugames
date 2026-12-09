<?php

namespace App\Models;

use App\Services\Billing\Refunds\RefundGatewayResult;
use App\Support\Billing\ProviderPayload;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int|null $payment_id
 * @property int $provider_id
 * @property string|null $external_id
 * @property string $type
 * @property string|null $idempotency_key
 * @property string $status
 * @property int|null $amount_minor
 * @property bool $fee_returned
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property array<string, mixed>|null $payload
 * @property-read Payment|null $payment
 * @property-read PaymentProvider $provider
 */
class PaymentTransaction extends Model
{
    protected $fillable = [
        'payment_id',
        'provider_id',
        'external_id',
        'type',
        'idempotency_key',
        'status',
        'amount_minor',
        'fee_returned',
        'payload',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'fee_returned' => 'boolean',
            'payload' => ProviderPayload::class.':'.ProviderPayload::ENCRYPTED,
        ];
    }

    protected static function booted(): void
    {
        static::saving(function (self $transaction): void {
            if ($transaction->type !== 'refund'
                || $transaction->status !== RefundGatewayResult::REFUNDED
                || ($transaction->exists && ! $transaction->isDirty('status'))) {
                return;
            }

            $transaction->fee_returned = $transaction->refundsProviderFee();
        });
    }

    private function refundsProviderFee(): bool
    {
        $payment = Payment::query()->with('provider')->find($this->payment_id);

        if (! $payment instanceof Payment || $payment->paid_at === null) {
            return false;
        }

        $hours = config('edugames.payments.settlement.fee_returned_within_hours.'.(string) $payment->provider?->code);

        if (! is_int($hours)) {
            return false;
        }

        return $this->freshTimestamp()->startOfSecond()->lessThanOrEqualTo($payment->paid_at->copy()->addHours($hours));
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(PaymentProvider::class);
    }
}
