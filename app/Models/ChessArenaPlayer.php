<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $chess_arena_id
 * @property int $user_id
 * @property int $points
 * @property int $games
 * @property int $wins
 * @property int $draws
 * @property int $losses
 * @property int $streak
 * @property int|null $performance
 * @property int|null $final_rank
 */
class ChessArenaPlayer extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'chess_arena_id',
        'user_id',
        'points',
        'games',
        'wins',
        'draws',
        'losses',
        'streak',
        'performance',
        'final_rank',
    ];

    protected function casts(): array
    {
        return [
            'chess_arena_id' => 'integer',
            'user_id' => 'integer',
            'points' => 'integer',
            'games' => 'integer',
            'wins' => 'integer',
            'draws' => 'integer',
            'losses' => 'integer',
            'streak' => 'integer',
            'performance' => 'integer',
            'final_rank' => 'integer',
        ];
    }

    public function arena(): BelongsTo
    {
        return $this->belongsTo(ChessArena::class, 'chess_arena_id');
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
