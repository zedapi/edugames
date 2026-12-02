<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DailyGameCountryStat extends Model
{
    protected $fillable = [
        'stat_date',
        'game_context',
        'game_key',
        'country_code',
        'unique_visitors',
        'plays_count',
    ];

    protected function casts(): array
    {
        return [
            'stat_date' => 'date',
            'unique_visitors' => 'integer',
            'plays_count' => 'integer',
        ];
    }
}
