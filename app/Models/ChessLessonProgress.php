<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ChessLessonProgress extends Model
{
    public $timestamps = false;

    protected $table = 'chess_lesson_progress';

    protected $fillable = ['user_id', 'lesson', 'completed_at'];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'completed_at' => 'datetime',
        ];
    }
}
