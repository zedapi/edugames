<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * Current bookmark state is a row, not a fold over the event log: folding raced on two
 * concurrent taps and grew without bound.
 *
 * @property int $book_id
 * @property int|null $user_id
 * @property string $identity_key
 */
class LibraryBookSave extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = ['book_id', 'user_id', 'identity_key', 'created_at'];

    protected function casts(): array
    {
        return ['created_at' => 'datetime'];
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(LibraryBook::class, 'book_id');
    }
}
