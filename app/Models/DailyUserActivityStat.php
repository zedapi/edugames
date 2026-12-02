<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyUserActivityStat extends Model
{
    protected $fillable = [
        'stat_date',
        'actor_key',
        'user_id',
        'event_key',
        'context_key',
        'total_count',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'stat_date' => 'date',
            'total_count' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
