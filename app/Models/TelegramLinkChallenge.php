<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $attempts
 * @property \Illuminate\Support\Carbon|null $expires_at
 * @property \Illuminate\Support\Carbon|null $consumed_at
 * @property \Illuminate\Support\Carbon|null $revoked_at
 */
class TelegramLinkChallenge extends Model
{
    public const PURPOSE_PROFILE_LINK = 'profile_link';

    protected $fillable = [
        'user_id',
        'purpose',
        'token_hash',
        'code_hash',
        'attempts',
        'expires_at',
        'consumed_at',
        'revoked_at',
        'audit_correlation_id',
    ];

    /** Challenge digests and the audit correlation are never client-facing. */
    protected $hidden = [
        'token_hash',
        'code_hash',
        'audit_correlation_id',
    ];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'expires_at' => 'datetime',
            'consumed_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
