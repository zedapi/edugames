<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DailyActiveGuestCountryStat extends Model
{
    protected $fillable = [
        'stat_date',
        'country_code',
        'guests_count',
    ];

    protected function casts(): array
    {
        return [
            'stat_date' => 'date',
            'guests_count' => 'integer',
        ];
    }
}
