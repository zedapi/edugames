<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DailyActiveCountryStat extends Model
{
    protected $fillable = [
        'stat_date',
        'country_code',
        'users_count',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'stat_date' => 'date',
            'users_count' => 'integer',
            'completed_at' => 'datetime',
        ];
    }
}
