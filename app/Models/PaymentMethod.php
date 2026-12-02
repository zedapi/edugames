<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property int $user_id
 * @property int|null $provider_id
 * @property string $provider
 * @property string $card_token
 * @property string|null $card_number_masked
 * @property string|null $card_type
 * @property string|null $phone_masked
 * @property string $status
 * @property bool $is_default
 * @property \Illuminate\Support\Carbon|null $verified_at
 * @property \Illuminate\Support\Carbon|null $last_used_at
 * @property \Illuminate\Support\Carbon|null $expires_at
 * @property array<string, mixed>|null $metadata
 */
class PaymentMethod extends Model
{
    use SoftDeletes;

    public const STATUS_PENDING = 'pending_verification';

    public const STATUS_ACTIVE = 'active';

    public const STATUS_FAILED = 'failed';

    public const STATUS_REMOVED = 'removed';

    protected $fillable = [
        'user_id',
        'provider_id',
        'provider',
        'card_token',
        'card_number_masked',
        'card_type',
        'phone_masked',
        'status',
        'is_default',
        'verified_at',
        'last_used_at',
        'expires_at',
        'metadata',
    ];

    protected $hidden = [
        'card_token',
    ];

    protected function casts(): array
    {
        return [
            // Never store the provider card token in plaintext.
            'card_token' => 'encrypted',
            'is_default' => 'boolean',
            'verified_at' => 'datetime',
            'last_used_at' => 'datetime',
            'expires_at' => 'datetime',
            'metadata' => 'array',
        ];
    }

    public function isActive(): bool
    {
        return $this->status === self::STATUS_ACTIVE;
    }

    public function isExpired(): bool
    {
        return $this->expires_at !== null && $this->expires_at->isPast();
    }

    public function isChargeable(): bool
    {
        return $this->isActive() && ! $this->isExpired() && $this->deleted_at === null;
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(PaymentProvider::class, 'provider_id');
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }
}
