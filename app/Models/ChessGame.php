<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property string $public_id
 * @property string $mode
 * @property bool $rated
 * @property string|null $rating_class
 * @property int|null $time_initial
 * @property int|null $time_increment
 * @property int|null $white_user_id
 * @property int|null $black_user_id
 * @property string $result
 * @property string $reason
 * @property string $moves
 * @property int $ply_count
 * @property int|null $white_rating_before
 * @property int|null $white_rating_after
 * @property int|null $black_rating_before
 * @property int|null $black_rating_after
 * @property string|null $rating_note
 * @property int|null $chess_arena_id
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon|null $ended_at
 * @property \App\Models\User|null $white
 * @property \App\Models\User|null $black
 * @property \App\Models\ChessArena|null $arena
 */
class ChessGame extends Model
{
    protected $fillable = [
        'public_id',
        'mode',
        'rated',
        'rating_class',
        'time_initial',
        'time_increment',
        'white_user_id',
        'black_user_id',
        'result',
        'reason',
        'moves',
        'ply_count',
        'white_rating_before',
        'white_rating_after',
        'black_rating_before',
        'black_rating_after',
        'rating_note',
        'chess_arena_id',
        'started_at',
        'ended_at',
    ];

    protected function casts(): array
    {
        return [
            'rated' => 'boolean',
            'time_initial' => 'integer',
            'time_increment' => 'integer',
            'white_user_id' => 'integer',
            'black_user_id' => 'integer',
            'ply_count' => 'integer',
            'white_rating_before' => 'integer',
            'white_rating_after' => 'integer',
            'black_rating_before' => 'integer',
            'black_rating_after' => 'integer',
            'chess_arena_id' => 'integer',
            'started_at' => 'datetime',
            'ended_at' => 'datetime',
        ];
    }

    public function white(): BelongsTo
    {
        return $this->belongsTo(User::class, 'white_user_id');
    }

    public function black(): BelongsTo
    {
        return $this->belongsTo(User::class, 'black_user_id');
    }

    public function arena(): BelongsTo
    {
        return $this->belongsTo(ChessArena::class, 'chess_arena_id');
    }

    public function reports(): HasMany
    {
        return $this->hasMany(ChessReport::class, 'chess_game_id');
    }

    /**
     * @return list<string>
     */
    public function moveList(): array
    {
        return preg_split('/\s+/', trim((string) $this->moves), -1, PREG_SPLIT_NO_EMPTY) ?: [];
    }

    public function sideOf(int $userId): ?string
    {
        if ($userId < 1) {
            return null;
        }

        return match (true) {
            (int) $this->white_user_id === $userId => 'white',
            (int) $this->black_user_id === $userId => 'black',
            default => null,
        };
    }
}
