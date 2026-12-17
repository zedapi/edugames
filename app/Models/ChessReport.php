<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $chess_game_id
 * @property int $reporter_user_id
 * @property int $reported_user_id
 * @property string $reason
 * @property \Illuminate\Support\Carbon $created_at
 */
class ChessReport extends Model
{
    public const UPDATED_AT = null;

    protected $fillable = [
        'chess_game_id',
        'reporter_user_id',
        'reported_user_id',
        'reason',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'chess_game_id' => 'integer',
            'reporter_user_id' => 'integer',
            'reported_user_id' => 'integer',
            'created_at' => 'datetime',
        ];
    }

    public function game(): BelongsTo
    {
        return $this->belongsTo(ChessGame::class, 'chess_game_id');
    }

    public function reporter(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reporter_user_id');
    }

    public function reported(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reported_user_id');
    }
}
