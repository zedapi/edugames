<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $region_id
 * @property int $soato_id
 * @property string $name_uz
 * @property string $name_oz
 * @property string|null $name_ru
 * @property bool $is_active
 */
class District extends Model
{
    protected $fillable = [
        'region_id',
        'soato_id',
        'name_uz',
        'name_oz',
        'name_ru',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'soato_id' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->where('is_active', true);
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function villages(): HasMany
    {
        return $this->hasMany(Village::class);
    }
}
