<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class DailyActiveGuestTotal extends Model
{
    protected $fillable = [
        'stat_date',
        'guests_count',
        'completed_at',
    ];

    protected function casts(): array
    {
        return [
            'stat_date' => 'date',
            'guests_count' => 'integer',
            'completed_at' => 'datetime',
        ];
    }
}
