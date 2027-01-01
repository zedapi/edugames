<?php

namespace App\Models;

use App\Enums\PaymentStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Carbon;

/**
 * @property int $id
 * @property int $organization_subscription_id
 * @property string $kind
 * @property int $part
 * @property int|null $payment_id
 * @property int|null $organization_invoice_id
 * @property int|null $granted_by_admin_id
 * @property string|null $grant_key
 * @property string|null $received_via
 * @property int $seats
 * @property int|null $months
 * @property int $unit_price_minor
 * @property int $total_price_minor
 * @property Carbon|null $starts_at
 * @property Carbon|null $ends_at
 * @property string $status
 * @property string|null $reason
 * @property Carbon|null $applied_at
 * @property Carbon|null $reversed_at
 * @property int|null $decided_by_admin_id
 * @property Carbon|null $created_at
 * @property Carbon|null $updated_at
 * @property-read OrganizationSubscription|null $licence
 * @property-read Payment|null $payment
 * @property-read OrganizationInvoice|null $invoice
 */
class OrganizationLicenceEntry extends Model
{
    public const KIND_PERIOD = 'period';

    public const KIND_SEATS = 'seats';

    public const STATUS_APPLIED = 'applied';

    public const STATUS_DEFERRED = 'deferred';

    public const STATUS_REVERSED = 'reversed';

    public const REASON_ADOPTED = 'adopted';

    public const REASON_REFUNDED = 'refunded';

    public const REASON_RETURNED = 'returned';

    public const REASON_REFUND_WAITS = 'refund_waits';

    public const REASON_REFUND_KEPT = 'refund_kept';

    public const REASON_COVERED = 'covered';

    /** A refunded row carrying one of these is known to this code: it waits or stays. */
    private const REFUND_SEEN_REASONS = [self::REASON_REFUND_WAITS, self::REASON_REFUND_KEPT];

    protected $fillable = [
        'organization_subscription_id',
        'kind',
        'part',
        'payment_id',
        'organization_invoice_id',
        'granted_by_admin_id',
        'grant_key',
        'received_via',
        'seats',
        'months',
        'unit_price_minor',
        'total_price_minor',
        'starts_at',
        'ends_at',
        'status',
        'reason',
        'applied_at',
        'reversed_at',
        'decided_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'organization_subscription_id' => 'integer',
            'part' => 'integer',
            'payment_id' => 'integer',
            'organization_invoice_id' => 'integer',
            'granted_by_admin_id' => 'integer',
            'seats' => 'integer',
            'months' => 'integer',
            'unit_price_minor' => 'integer',
            'total_price_minor' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'applied_at' => 'datetime',
            'reversed_at' => 'datetime',
            'decided_by_admin_id' => 'integer',
        ];
    }

    public function licence(): BelongsTo
    {
        return $this->belongsTo(OrganizationSubscription::class, 'organization_subscription_id');
    }

    public function payment(): BelongsTo
    {
        return $this->belongsTo(Payment::class);
    }

    public function invoice(): BelongsTo
    {
        return $this->belongsTo(OrganizationInvoice::class, 'organization_invoice_id');
    }

    /**
     * Periods our staff gave and nobody paid for on the site: money taken elsewhere can
     * still be entered for them.
     *
     * @param  Builder<OrganizationLicenceEntry>  $query
     */
    public function scopeGivenWithoutPayment(Builder $query): void
    {
        $query->where($query->qualifyColumn('kind'), self::KIND_PERIOD)
            ->where($query->qualifyColumn('status'), self::STATUS_APPLIED)
            ->whereNotNull($query->qualifyColumn('granted_by_admin_id'))
            ->whereNull($query->qualifyColumn('payment_id'))
            ->whereNull($query->qualifyColumn('organization_invoice_id'));
    }

    /**
     * Applied while its money is back with the payer: a refund this code settles takes the
     * row back, marks it as waiting or records that our staff kept it, so any other such row
     * was left by a release without rows.
     *
     * @param  Builder<OrganizationLicenceEntry>  $query
     */
    public function scopeLeftByRefund(Builder $query): void
    {
        $query->where($query->qualifyColumn('status'), self::STATUS_APPLIED)
            ->where(fn (Builder $entries) => $entries
                ->whereNull($entries->qualifyColumn('reason'))
                ->orWhereNotIn($entries->qualifyColumn('reason'), self::REFUND_SEEN_REASONS))
            ->whereHas('payment', fn (Builder $payment) => $payment->where('status', PaymentStatus::Refunded->value));
    }

    public function isLeftByRefund(): bool
    {
        return $this->status === self::STATUS_APPLIED
            && ! in_array($this->reason, self::REFUND_SEEN_REASONS, true)
            && $this->payment_id !== null
            && $this->payment?->status === PaymentStatus::Refunded;
    }

    /**
     * The stored price is the price of one plan period, whatever the row's own length.
     */
    public function priceMinor(?int $planMonths): int
    {
        return intdiv((int) $this->total_price_minor * max(1, (int) $this->months), max(1, (int) ($planMonths ?: $this->months)));
    }

    /**
     * @param  Builder<OrganizationLicenceEntry>  $query
     */
    public function scopeAwaitingDecision(Builder $query): void
    {
        $query->where(fn (Builder $entries) => $entries
            ->where($entries->qualifyColumn('status'), self::STATUS_DEFERRED)
            ->orWhere(fn (Builder $waiting) => $waiting
                ->where($entries->qualifyColumn('status'), self::STATUS_APPLIED)
                ->where($entries->qualifyColumn('reason'), self::REASON_REFUND_WAITS)));
    }

    public function awaitsDecision(): bool
    {
        return $this->status === self::STATUS_DEFERRED
            || ($this->status === self::STATUS_APPLIED && $this->reason === self::REASON_REFUND_WAITS);
    }

    public function covers(Carbon $moment): bool
    {
        return $this->starts_at !== null
            && $this->ends_at !== null
            && $this->starts_at->lessThanOrEqualTo($moment)
            && $this->ends_at->greaterThan($moment);
    }
}
