<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $email_hash
 * @property string $reason
 * @property \Illuminate\Support\Carbon $suppressed_at
 * @property string|null $note
 */
class EmailSuppression extends Model
{
    public const REASON_BOUNCE = 'bounce';

    public const REASON_COMPLAINT = 'complaint';

    public const REASON_MANUAL = 'manual';

    public const REASON_INVALID = 'invalid';

    /**
     * The receiving side refused this host's own reputation, not the address. It is
     * recorded so an operator can see the refusal and its evidence, and it never
     * removes a recipient: the same address delivers again once we are delisted.
     */
    public const REASON_SENDER_BLOCKED = 'sender_blocked';

    /**
     * A denylist rather than an allowlist: an unrecognised reason keeps suppressing,
     * so a value added later cannot start mailing an address by omission (retro-06).
     */
    private const NON_SUPPRESSING_REASONS = [
        self::REASON_SENDER_BLOCKED,
    ];

    protected $fillable = [
        'email_hash',
        'user_id',
        'reason',
        'suppressed_at',
        'note',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'suppressed_at' => 'datetime',
        ];
    }

    /**
     * The suppression list outlives the account, so it never stores the address
     * itself — only a stable hash the sender can test a candidate against.
     */
    public static function hash(string $email): string
    {
        return hash('sha256', mb_strtolower(trim($email)));
    }

    public static function suppresses(string $email): bool
    {
        return static::query()->where('email_hash', static::hash($email))->suppressing()->exists();
    }

    /**
     * @param  Builder<EmailSuppression>  $query
     * @return Builder<EmailSuppression>
     */
    public function scopeSuppressing(Builder $query): Builder
    {
        return $query->whereNotIn('reason', self::NON_SUPPRESSING_REASONS);
    }
}
