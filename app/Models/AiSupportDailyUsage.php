<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property string $day
 * @property int $cost_usd_micros
 * @property int $runs
 * @property \Illuminate\Support\Carbon|null $breaker_alerted_at
 */
class AiSupportDailyUsage extends Model
{
    protected $table = 'ai_support_daily_usage';

    protected $primaryKey = 'day';

    public $incrementing = false;

    protected $keyType = 'string';

    protected $fillable = [
        'day',
        'cost_usd_micros',
        'runs',
        'breaker_alerted_at',
    ];

    protected function casts(): array
    {
        return [
            'cost_usd_micros' => 'integer',
            'runs' => 'integer',
            'breaker_alerted_at' => 'datetime',
        ];
    }
}
