<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class ReferralReward extends Model
{
    public const REASON_CREDITS = 'credits';

    public const REASON_PLUS_MILESTONE = 'plus_milestone';

    public const REASON_INVITEE_CREDITS = 'invitee_credits';

    protected $fillable = [
        'user_id',
        'reason',
        'referral_id',
        'days',
        'credits',
        'subscription_id',
        'granted_at',
    ];

    protected function casts(): array
    {
        return [
            'credits' => 'array',
            'days' => 'integer',
            'granted_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function referral(): BelongsTo
    {
        return $this->belongsTo(Referral::class);
    }
}
