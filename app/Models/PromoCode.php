<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $code
 * @property string $type
 * @property int $value_minor
 * @property string $currency
 */
class PromoCode extends Model
{
    protected $fillable = [
        'code',
        'type',
        'value_minor',
        'currency',
        'max_uses',
        'per_user_limit',
        'starts_at',
        'ends_at',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'value_minor' => 'integer',
            'max_uses' => 'integer',
            'per_user_limit' => 'integer',
            'uses_count' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'is_active' => 'boolean',
        ];
    }

    public static function normalizeCode(string $code): string
    {
        return Str::upper(preg_replace('/[^A-Z0-9_-]/i', '', trim($code)) ?? '');
    }

    public function plans(): BelongsToMany
    {
        return $this->belongsToMany(Plan::class, 'promo_code_plan');
    }

    public function redemptions(): HasMany
    {
        return $this->hasMany(PromoCodeRedemption::class);
    }
}
