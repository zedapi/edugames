<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $group
 * @property string $key
 * @property string $type
 * @property mixed $value
 * @property int|null $updated_by_id
 * @property-read User|null $updatedBy
 */
class AppSetting extends Model
{
    protected $fillable = [
        'group',
        'key',
        'type',
        'value',
        'updated_by_id',
    ];

    protected function casts(): array
    {
        return [
            'updated_by_id' => 'integer',
        ];
    }

    public function updatedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'updated_by_id');
    }

    public function getValueAttribute(?string $value): mixed
    {
        if ($value === null || $value === '') {
            return null;
        }

        return json_decode($value, true, 512, JSON_THROW_ON_ERROR);
    }

    public function setValueAttribute(mixed $value): void
    {
        $this->attributes['value'] = json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    }
}
