<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $lesson_id
 * @property int $user_id
 * @property int $stars
 * @property string|null $comment
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 */
class LessonRating extends Model
{
    protected $fillable = [
        'lesson_id',
        'user_id',
        'stars',
        'comment',
    ];

    protected $hidden = [
        'user_id',
        'comment',
    ];

    protected function casts(): array
    {
        return [
            'lesson_id' => 'integer',
            'user_id' => 'integer',
            'stars' => 'integer',
        ];
    }

    /**
     * @return BelongsTo<Lesson, $this>
     */
    public function lesson(): BelongsTo
    {
        return $this->belongsTo(Lesson::class);
    }
}
