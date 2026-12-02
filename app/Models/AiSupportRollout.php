<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property string $mode
 * @property int $percentage
 * @property array<int, string>|null $categories_live
 * @property int $rollout_epoch
 * @property bool $fallback_enabled
 * @property \Illuminate\Support\Carbon|null $counsel_approved_at
 * @property string|null $updated_by
 */
class AiSupportRollout extends Model
{
    public const MODE_OFF = 'off';

    public const MODE_SHADOW = 'shadow';

    public const MODE_LIVE = 'live';

    protected $table = 'ai_support_rollout';

    public $incrementing = false;

    protected $fillable = [
        'id',
        'mode',
        'percentage',
        'categories_live',
        'rollout_epoch',
        'fallback_enabled',
        'counsel_approved_at',
        'updated_by',
    ];

    protected function casts(): array
    {
        return [
            'percentage' => 'integer',
            'categories_live' => 'array',
            'rollout_epoch' => 'integer',
            'fallback_enabled' => 'boolean',
            'counsel_approved_at' => 'date',
        ];
    }

    /**
     * @return list<string>
     */
    public static function modes(): array
    {
        return [self::MODE_OFF, self::MODE_SHADOW, self::MODE_LIVE];
    }

    public static function rank(string $mode): int
    {
        return match ($mode) {
            self::MODE_SHADOW => 1,
            self::MODE_LIVE => 2,
            default => 0,
        };
    }
}
