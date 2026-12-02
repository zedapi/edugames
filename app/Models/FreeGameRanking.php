<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class FreeGameRanking extends Model
{
    protected $fillable = [
        'game_slug',
        'user_id',
        'identity_key',
        'username',
        'level',
        'score',
        'duration_seconds',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'level' => 'integer',
            'score' => 'integer',
            'duration_seconds' => 'integer',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
