<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $user_id
 * @property int $subscription_id
 * @property string $feature_key
 * @property string $scope
 * @property int $used_count
 * @property int $credits_used
 * @property \Illuminate\Support\Carbon|null $period_starts_at
 * @property \Illuminate\Support\Carbon|null $period_ends_at
 */
class FeatureUsage extends Model
{
    protected $fillable = [
        'user_id',
        'subscription_id',
        'feature_key',
        'scope',
        'period_starts_at',
        'period_ends_at',
    ];

    protected function casts(): array
    {
        return [
            'period_starts_at' => 'datetime',
            'period_ends_at' => 'datetime',
        ];
    }
}
