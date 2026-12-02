<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $book_id
 * @property int|null $user_id
 * @property string $identity_key
 * @property int $last_page
 */
class LibraryReadingProgress extends Model
{
    protected $table = 'library_reading_progress';

    protected $fillable = ['book_id', 'user_id', 'identity_key', 'last_page'];

    protected function casts(): array
    {
        return ['last_page' => 'integer'];
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(LibraryBook::class, 'book_id');
    }
}
