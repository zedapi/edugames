<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One immutable record of a decision about an e-mail category.
 *
 * @property int $id
 * @property int $user_id
 * @property string $category
 * @property string $state
 * @property string $source
 * @property string|null $note
 * @property int|null $recorded_by_id
 * @property string|null $locale
 * @property string|null $ip_hash
 * @property \Illuminate\Support\Carbon $accepted_at
 */
class UserEmailPreferenceEvent extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'user_id',
        'category',
        'state',
        'source',
        'note',
        'recorded_by_id',
        'locale',
        'ip_hash',
        'accepted_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'recorded_by_id' => 'integer',
            'accepted_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_id');
    }
}
