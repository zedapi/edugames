<?php

namespace App\Models;

use App\Services\Materials\PresentationAllowance;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $public_id
 * @property int $user_id
 * @property string $kind
 * @property string $status
 * @property string|null $in_flight_owner
 * @property string $locale
 * @property int|null $saved_item_id
 * @property string|null $lease_token
 * @property \Illuminate\Support\Carbon|null $lease_expires_at
 * @property \Illuminate\Support\Carbon|null $started_at
 * @property \Illuminate\Support\Carbon|null $finished_at
 * @property \Illuminate\Support\Carbon|null $meter_spent_at
 * @property \Illuminate\Support\Carbon|null $quota_refunded_at
 * @property int|null $feature_usage_id
 * @property string|null $usage_unit
 * @property string|null $error_code
 * @property string|null $error_message
 * @property string|null $superseded_reason
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read User|null $user
 * @property-read SavedItem|null $savedItem
 */
class AiMaterialAttempt extends Model
{
    public const KIND_CROSSWORD = 'crossword';

    public const KIND_TOPIC = 'topic';

    public const KIND_PRESENTATION = 'presentation';

    public const KIND_READING = 'reading';

    public const STATUS_QUEUED = 'queued';

    public const STATUS_RUNNING = 'running';

    public const STATUS_COMPLETED = 'completed';

    public const STATUS_SUPERSEDED = 'superseded';

    public const STATUS_FAILED = 'failed';

    public const IN_FLIGHT_STATUSES = [self::STATUS_QUEUED, self::STATUS_RUNNING];

    public const TERMINAL_STATUSES = [self::STATUS_COMPLETED, self::STATUS_SUPERSEDED, self::STATUS_FAILED];

    protected $fillable = [
        'public_id',
        'user_id',
        'kind',
        'status',
        'in_flight_owner',
        'locale',
        'saved_item_id',
        'lease_token',
        'lease_expires_at',
        'started_at',
        'finished_at',
        'meter_spent_at',
        'quota_refunded_at',
        'feature_usage_id',
        'usage_unit',
        'error_code',
        'error_message',
        'superseded_reason',
    ];

    protected function casts(): array
    {
        return [
            'lease_expires_at' => 'datetime',
            'started_at' => 'datetime',
            'finished_at' => 'datetime',
            'meter_spent_at' => 'datetime',
            'quota_refunded_at' => 'datetime',
            'feature_usage_id' => 'integer',
        ];
    }

    public static function featureKeyFor(string $kind): string
    {
        return match ($kind) {
            self::KIND_PRESENTATION => PresentationAllowance::FEATURE,
            self::KIND_TOPIC => 'topic',
            default => 'crossword',
        };
    }

    public function getRouteKeyName(): string
    {
        return 'public_id';
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function savedItem(): BelongsTo
    {
        return $this->belongsTo(SavedItem::class);
    }

    public function isTerminal(): bool
    {
        return in_array($this->status, self::TERMINAL_STATUSES, true);
    }
}
