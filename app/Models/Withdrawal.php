<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Support\Carbon;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $public_id
 * @property int $amount_minor
 * @property string $currency
 * @property string $status
 * @property bool $requires_review
 * @property string $destination_type
 * @property string $destination_label
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $processed_at
 * @property-read User|null $requestedBy
 * @property-read User|null $reviewedBy
 * @property-read User|null $deletedBy
 */
class Withdrawal extends Model
{
    use SoftDeletes;

    public const STATUS_PENDING = 'pending';

    public const STATUS_PROCESSING = 'processing';

    public const STATUS_PAID = 'paid';

    public const STATUS_CANCELLED = 'cancelled';

    public const DESTINATION_BANK_CARD = 'bank_card';

    public const DESTINATION_BANK_ACCOUNT = 'bank_account';

    public const DESTINATION_CASH = 'cash';

    public const DESTINATION_OTHER = 'other';

    protected $fillable = [
        'public_id',
        'amount_minor',
        'currency',
        'status',
        'requires_review',
        'destination_type',
        'destination_label',
        'reference',
        'note',
        'requested_by_id',
        'reviewed_by_id',
        'processed_at',
        'deleted_by_id',
        'deleted_reason',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'requires_review' => 'boolean',
            'processed_at' => 'datetime',
        ];
    }

    public static function statuses(): array
    {
        return [
            self::STATUS_PENDING,
            self::STATUS_PROCESSING,
            self::STATUS_PAID,
            self::STATUS_CANCELLED,
        ];
    }

    public static function destinationTypes(): array
    {
        return [
            self::DESTINATION_BANK_CARD,
            self::DESTINATION_BANK_ACCOUNT,
            self::DESTINATION_CASH,
            self::DESTINATION_OTHER,
        ];
    }

    public static function committedStatuses(): array
    {
        return [
            self::STATUS_PENDING,
            self::STATUS_PROCESSING,
            self::STATUS_PAID,
        ];
    }

    public static function affectsBalance(string $status): bool
    {
        return in_array($status, self::committedStatuses(), true);
    }

    public static function isValidWithdrawalId(string $withdrawalId): bool
    {
        return (bool) preg_match('/^WDR-\d{8}-[A-Z0-9]{6,12}$/', $withdrawalId);
    }

    public static function formatDisplayReference(mixed $date, ?string $publicId, int|string|null $fallback = null): string
    {
        $resolvedDate = $date ? Carbon::parse($date)->timezone(config('app.timezone')) : now()->timezone(config('app.timezone'));
        $rawId = Str::upper(trim((string) $publicId));
        $normalizedId = Str::upper((string) preg_replace('/[^a-z0-9]/i', '', $rawId));

        if (self::isValidWithdrawalId($rawId)) {
            return $rawId;
        }

        $suffix = self::displayReferenceSuffix($normalizedId, $fallback);

        return 'WDR-'.$resolvedDate->format('Ymd').'-'.$suffix;
    }

    public function displayReference(): string
    {
        return self::formatDisplayReference(
            $this->created_at ?: $this->updated_at,
            $this->public_id,
            $this->getKey(),
        );
    }

    public function requestedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'requested_by_id')->withTrashed();
    }

    public function reviewedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'reviewed_by_id')->withTrashed();
    }

    public function deletedBy(): BelongsTo
    {
        return $this->belongsTo(User::class, 'deleted_by_id')->withTrashed();
    }

    private static function displayReferenceSuffix(string $normalizedId, int|string|null $fallback = null): string
    {
        $seedSource = $normalizedId !== '' ? $normalizedId : (string) ($fallback ?? Str::uuid());
        $seed = substr(hash('sha1', $seedSource), 0, 12);
        $encoded = Str::upper(base_convert($seed, 16, 36));

        return str_pad(substr($encoded, -8), 8, '0', STR_PAD_LEFT);
    }
}
