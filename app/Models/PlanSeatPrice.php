<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $plan_id
 * @property int $min_seats
 * @property int|null $max_seats
 * @property int $unit_price_minor
 * @property-read Plan $plan
 */
class PlanSeatPrice extends Model
{
    protected $fillable = [
        'plan_id',
        'min_seats',
        'max_seats',
        'unit_price_minor',
    ];

    protected function casts(): array
    {
        return [
            'plan_id' => 'integer',
            'min_seats' => 'integer',
            'max_seats' => 'integer',
            'unit_price_minor' => 'integer',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function covers(int $seats): bool
    {
        return $seats >= $this->min_seats
            && ($this->max_seats === null || $seats <= $this->max_seats);
    }
}
