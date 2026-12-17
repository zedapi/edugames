<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property string $public_id
 * @property string $title
 * @property string $time_control
 * @property \Illuminate\Support\Carbon $starts_at
 * @property \Illuminate\Support\Carbon $ends_at
 * @property \Illuminate\Support\Carbon|null $cancelled_at
 * @property \Illuminate\Support\Carbon|null $finalized_at
 * @property int|null $created_by
 * @property int|null $players_count
 */
class ChessArena extends Model
{
    public const STATUS_UPCOMING = 'upcoming';

    public const STATUS_RUNNING = 'running';

    public const STATUS_FINISHED = 'finished';

    public const STATUS_CANCELLED = 'cancelled';

    protected $fillable = [
        'public_id',
        'title',
        'time_control',
        'starts_at',
        'ends_at',
        'cancelled_at',
        'finalized_at',
        'created_by',
    ];

    protected function casts(): array
    {
        return [
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'finalized_at' => 'datetime',
            'created_by' => 'integer',
        ];
    }

    public function players(): HasMany
    {
        return $this->hasMany(ChessArenaPlayer::class, 'chess_arena_id');
    }

    public function creator(): BelongsTo
    {
        return $this->belongsTo(User::class, 'created_by');
    }

    public function status(?Carbon $now = null): string
    {
        $now ??= now();

        return match (true) {
            $this->cancelled_at !== null => self::STATUS_CANCELLED,
            $now->lt($this->starts_at) => self::STATUS_UPCOMING,
            $now->lt($this->ends_at) => self::STATUS_RUNNING,
            default => self::STATUS_FINISHED,
        };
    }

    public function hasStarted(?Carbon $now = null): bool
    {
        return ($now ?? now())->gte($this->starts_at);
    }

    public function countsUntil(): Carbon
    {
        $end = $this->ends_at;

        return $this->cancelled_at !== null && $this->cancelled_at->lt($end) ? $this->cancelled_at : $end;
    }
}
