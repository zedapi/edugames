<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class DailyUserCountryStat extends Model
{
    protected $fillable = [
        'stat_date',
        'user_id',
        'country_code',
        'events_count',
    ];

    protected function casts(): array
    {
        return [
            'stat_date' => 'date',
            'user_id' => 'integer',
            'events_count' => 'integer',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
