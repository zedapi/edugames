<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Append-only analytics. The unique key on
 * `(book_id, identity_key, event_type, event_date)` is what makes the counter in
 * LibraryBookManagementService idempotent; a preceding read is not.
 *
 * @property int $book_id
 * @property int|null $user_id
 * @property string $identity_key
 * @property string $event_type
 * @property \Illuminate\Support\Carbon|null $event_date
 * @property int|null $page_number
 */
class LibraryBookEvent extends Model
{
    public const UPDATED_AT = null;

    public const TYPE_OPEN = 'open';

    public const TYPE_PAGE = 'page';

    public const TYPE_DOWNLOAD = 'download';

    public const TYPE_SAVE = 'save';

    public const TYPE_UNSAVE = 'unsave';

    /**
     * The two that carry a date and are therefore de-duplicated by the unique key.
     */
    public const COUNTED_TYPES = [self::TYPE_OPEN, self::TYPE_DOWNLOAD];

    /**
     * The date the dedup unique key keys on. NULLs compare distinct in both MySQL and
     * SQLite, so a counted row written without one silently stops de-duplicating and the
     * counter beside it starts double-counting. Deriving it here rather than at each call
     * site is what keeps that from being a thing a writer can forget.
     */
    public static function dedupDateFor(string $eventType): ?string
    {
        return in_array($eventType, self::COUNTED_TYPES, true) ? now()->toDateString() : null;
    }

    protected $fillable = [
        'book_id',
        'user_id',
        'identity_key',
        'event_type',
        'event_date',
        'page_number',
        'ip_hash',
        'user_agent_hash',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'event_date' => 'date',
            'page_number' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(LibraryBook::class, 'book_id');
    }
}
