<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $soato_id
 * @property string $name_uz
 * @property string $name_oz
 * @property string|null $name_ru
 * @property bool $is_active
 */
class Region extends Model
{
    protected $fillable = [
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

    public function districts(): HasMany
    {
        return $this->hasMany(District::class);
    }
}
