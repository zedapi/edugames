<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property string $telegram_user_id
 * @property string $telegram_chat_id
 * @property string|null $locale
 * @property array<int, string>|null $categories
 * @property \Illuminate\Support\Carbon|null $linked_at
 * @property \Illuminate\Support\Carbon|null $last_success_at
 * @property \Illuminate\Support\Carbon|null $last_failure_at
 * @property \Illuminate\Support\Carbon|null $disabled_at
 * @property \Illuminate\Support\Carbon|null $revoked_at
 * @property string|null $stop_confirm_update_id
 * @property \Illuminate\Support\Carbon|null $stop_confirm_expires_at
 */
class TelegramConnection extends Model
{
    protected $fillable = [
        'user_id',
        'telegram_user_id',
        'telegram_chat_id',
        'active_identity',
        'locale',
        'categories',
        'linked_at',
        'last_success_at',
        'last_failure_at',
        'disabled_at',
        'revoked_at',
        'failure_code',
        'stop_confirm_update_id',
        'stop_confirm_expires_at',
    ];

    /** A live messaging address for the account holder; never client-facing. */
    protected $hidden = [
        'telegram_user_id',
        'telegram_chat_id',
        'active_identity',
    ];

    protected function casts(): array
    {
        return [
            'categories' => 'array',
            'linked_at' => 'datetime',
            'stop_confirm_expires_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
            'disabled_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at')->whereNull('disabled_at');
    }

    /**
     * Unique key backing `telegram_connections_active_identity_unique`. It is
     * NULL once revoked, which frees the Telegram identity for another user
     * while the revoked row is kept for audit.
     */
    public static function identityKey(string $telegramUserId, string $telegramChatId): string
    {
        return $telegramUserId.':'.$telegramChatId;
    }
}
