<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Referral extends Model
{
    public const STATUS_PENDING = 'pending';

    public const STATUS_QUALIFIED = 'qualified';

    public const STATUS_REJECTED = 'rejected';

    public const STATUS_VOIDED = 'voided';

    public const REASON_SELF = 'self';

    public const REASON_BANNED = 'banned';

    public const REASON_CAPPED = 'capped';

    public const REASON_EXPIRED = 'expired';

    protected $fillable = [
        'referrer_user_id',
        'invitee_user_id',
        'code',
        'status',
        'rejected_reason',
        'credit_amounts',
        'qualified_at',
        'voided_at',
        'voided_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'credit_amounts' => 'array',
            'qualified_at' => 'datetime',
            'voided_at' => 'datetime',
        ];
    }

    public function referrer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'referrer_user_id');
    }

    public function invitee(): BelongsTo
    {
        return $this->belongsTo(User::class, 'invitee_user_id');
    }
}
