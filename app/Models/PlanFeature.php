<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\Cache;

/**
 * @property int $id
 * @property int $plan_id
 * @property string $feature_key
 * @property int|null $limit_value
 * @property bool $unlimited
 * @property string|null $period
 * @property-read Plan|null $plan
 */
class PlanFeature extends Model
{
    protected $fillable = ['plan_id', 'feature_key', 'limit_value', 'unlimited', 'period'];

    protected function casts(): array
    {
        return ['limit_value' => 'integer', 'unlimited' => 'boolean'];
    }

    protected static function booted(): void
    {
        static::saving(static function (self $feature): void {
            if ($feature->unlimited) {
                $feature->limit_value = null;
            }
        });
        static::saved(static fn () => Cache::forget(Plan::PAID_PLANS_CACHE_KEY));
        static::deleted(static fn () => Cache::forget(Plan::PAID_PLANS_CACHE_KEY));
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }
}
