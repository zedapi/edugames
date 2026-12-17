<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property string $rating_class
 * @property float $rating
 * @property float $deviation
 * @property float $volatility
 * @property int $games
 * @property int $wins
 * @property int $draws
 * @property int $losses
 * @property int|null $peak
 * @property \Illuminate\Support\Carbon|null $last_played_at
 */
class ChessRating extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'rating_class',
        'rating',
        'deviation',
        'volatility',
        'games',
        'wins',
        'draws',
        'losses',
        'peak',
        'last_played_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'rating' => 'float',
            'deviation' => 'float',
            'volatility' => 'float',
            'games' => 'integer',
            'wins' => 'integer',
            'draws' => 'integer',
            'losses' => 'integer',
            'peak' => 'integer',
            'last_played_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
