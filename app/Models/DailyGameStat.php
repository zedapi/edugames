<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyGameStat extends Model
{
    protected $fillable = [
        'game_context',
        'game_key',
        'subject_key',
        'content_set_id',
        'stat_date',
        'plays_count',
        'unique_visitors',
    ];

    protected function casts(): array
    {
        return [
            'content_set_id' => 'integer',
            'stat_date' => 'date',
            'plays_count' => 'integer',
            'unique_visitors' => 'integer',
        ];
    }

    public function contentSet(): BelongsTo
    {
        return $this->belongsTo(ContentSet::class);
    }
}
