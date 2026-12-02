<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $book_id
 * @property int $grade_id
 * @property int|null $grade_number
 * @property-read EducationGrade|null $grade
 * @property-read LibraryBook|null $book
 */
class LibraryBookGrade extends Model
{
    public $timestamps = false;

    protected $fillable = ['book_id', 'grade_id', 'grade_number'];

    protected function casts(): array
    {
        return ['grade_number' => 'integer'];
    }

    public function book(): BelongsTo
    {
        return $this->belongsTo(LibraryBook::class, 'book_id');
    }

    public function grade(): BelongsTo
    {
        return $this->belongsTo(EducationGrade::class, 'grade_id');
    }
}
