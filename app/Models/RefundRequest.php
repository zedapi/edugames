<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $public_id
 * @property int $payment_id
 * @property int $user_id
 * @property int|null $support_ticket_id
 * @property int|null $open_user_id
 * @property int|null $reviewed_by_id
 * @property int|null $refund_transaction_id
 * @property string $status
 * @property string $reason
 * @property string|null $review_reason
 * @property \Illuminate\Support\Carbon|null $requested_at
 * @property \Illuminate\Support\Carbon|null $reviewed_at
 * @property \Illuminate\Support\Carbon|null $approved_at
 * @property \Illuminate\Support\Carbon|null $rejected_at
 * @property-read Payment|null $payment
 * @property-read User|null $user
 * @property-read User|null $reviewedBy
 * @property-read SupportTicket|null $supportTicket
 * @property-read PaymentTransaction|null $refundTransaction
 */
class RefundRequest extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_APPROVED = 'approved';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_REFUNDED = 'refunded';

    protected $fillable = [
        'public_id',
        'payment_id',
        'user_id',
        'support_ticket_id',
        'status',
        'reason',
        'review_reason',
        'reviewed_by_id',
        'refund_transaction_id',
        'requested_at',
        'reviewed_at',
        'approved_at',
        'rejected_at',
    ];

    /** Both casts decrypt on serialization, so serializing the row would emit the plaintext. */
    protected $hidden = [
        'reason',
        'review_reason',
    ];

    protected function casts(): array
    {
        return [
            'reason' => 'encrypted',
            'review_reason' => 'encrypted',
            'requested_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'approved_at' => 'datetime',
            'rejected_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $request): void {
            if (! $request->public_id) {
                $request->public_id = (string) Str::ulid();
            }
        });
    }

    /**
     * An approved request that never obtained its refund transaction is still closable:
     * no money has moved, and only a rejection frees the payer's open slot.
     */
    public function isRejectable(): bool
    {
        return $this->status === self::STATUS_PENDING
            || ($this->status === self::STATUS_APPROVED && $this->refund_transaction_id === null);
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_id');
    }

    public function supportTicket(): BelongsTo
    {
        return $this->belongsTo(SupportTicket::class, 'support_ticket_id');
    }

    public function refundTransaction(): BelongsTo
    {
        return $this->belongsTo(PaymentTransaction::class, 'refund_transaction_id');
    }
}
