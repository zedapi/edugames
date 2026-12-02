<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property string $category
 * @property string $state
 * @property string $source
 * @property string|null $note
 * @property int|null $recorded_by_id
 */
class UserEmailPreference extends Model
{
    public const STATE_SUBSCRIBED = 'subscribed';

    public const STATE_UNSUBSCRIBED = 'unsubscribed';

    public const SOURCE_PROFILE = 'profile';

    public const SOURCE_UNSUBSCRIBE_LINK = 'unsubscribe_link';

    public const SOURCE_ADMIN = 'admin';

    protected $fillable = [
        'user_id',
        'category',
        'state',
        'source',
        'note',
        'recorded_by_id',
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
     * The administrator who recorded the row, when it did not come from the
     * account holder's own click.
     *
     * @return BelongsTo<User, $this>
     */
    public function recordedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'recorded_by_id');
    }
}
