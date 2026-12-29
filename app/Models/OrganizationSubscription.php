<?php

namespace App\Models;

use App\Enums\OrganizationSubscriptionStatus;
use App\Services\Organizations\SeatCapacityService;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $organization_id
 * @property int|null $active_organization_id
 * @property int $plan_id
 * @property OrganizationSubscriptionStatus $status
 * @property int $seats_paid
 * @property int $seats_used
 * @property int|null $seats_next
 * @property int $unit_price_minor
 * @property int $total_price_minor
 * @property string $currency
 * @property string $billing_period
 * @property int $duration_months
 * @property string $purchase_channel
 * @property \Illuminate\Support\Carbon|null $current_period_starts_at
 * @property \Illuminate\Support\Carbon|null $usage_period_starts_at
 * @property \Illuminate\Support\Carbon|null $current_period_ends_at
 * @property \Illuminate\Support\Carbon|null $starts_at
 * @property \Illuminate\Support\Carbon|null $ends_at
 * @property bool $cancel_at_period_end
 * @property \Illuminate\Support\Carbon|null $cancelled_at
 * @property string|null $cancellation_reason
 * @property int|null $granted_by_admin_id
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read Organization|null $organization
 * @property-read Plan|null $plan
 * @property-read \Illuminate\Database\Eloquent\Collection<int, Subscription> $seatSubscriptions
 * @property-read \Illuminate\Database\Eloquent\Collection<int, OrganizationInvoice> $invoices
 * @property-read \Illuminate\Database\Eloquent\Collection<int, OrganizationLicenceEntry> $entries
 */
class OrganizationSubscription extends Model
{
    protected $fillable = [
        'organization_id',
        'active_organization_id',
        'plan_id',
        'status',
        'seats_paid',
        'seats_used',
        'seats_next',
        'unit_price_minor',
        'total_price_minor',
        'currency',
        'billing_period',
        'duration_months',
        'purchase_channel',
        'current_period_starts_at',
        'usage_period_starts_at',
        'current_period_ends_at',
        'starts_at',
        'ends_at',
        'cancel_at_period_end',
        'cancelled_at',
        'cancellation_reason',
        'granted_by_admin_id',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'active_organization_id' => 'integer',
            'plan_id' => 'integer',
            'status' => OrganizationSubscriptionStatus::class,
            'seats_paid' => 'integer',
            'seats_used' => 'integer',
            'seats_next' => 'integer',
            'unit_price_minor' => 'integer',
            'total_price_minor' => 'integer',
            'duration_months' => 'integer',
            'current_period_starts_at' => 'datetime',
            'usage_period_starts_at' => 'datetime',
            'current_period_ends_at' => 'datetime',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'cancel_at_period_end' => 'boolean',
            'cancelled_at' => 'datetime',
            'granted_by_admin_id' => 'integer',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function seatSubscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class, 'organization_subscription_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(OrganizationMember::class, 'organization_id', 'organization_id');
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(OrganizationInvoice::class);
    }

    /**
     * @return HasMany<OrganizationLicenceEntry, $this>
     */
    public function entries(): HasMany
    {
        return $this->hasMany(OrganizationLicenceEntry::class);
    }

    public function grantsAccess(): bool
    {
        return OrganizationSubscriptionStatus::normalize($this->status)->grantsAccess();
    }

    public function isUsable(?\Illuminate\Support\Carbon $at = null): bool
    {
        if (! $this->grantsAccess()) {
            return false;
        }

        // A licence with no end date is not an endless one: an absent period must fail
        // closed, or a row that ever lands without it stays valid forever and is never
        // picked up by the expiry sweep.
        return $this->current_period_ends_at !== null
            && $this->current_period_ends_at->greaterThan($at ?? now());
    }

    /**
     * The anchor a seat mirror adopts, and therefore the anchor `feature_usages`
     * keys on. It is not `current_period_starts_at`: that one moves on when a year paid
     * ahead begins, while the seats keep the quota period they are already spending.
     * This column moves only when a licence starts anew after a gap. A row predating it
     * falls back to the period start.
     */
    public function usagePeriodAnchor(): ?\Illuminate\Support\Carbon
    {
        return $this->usage_period_starts_at ?: $this->current_period_starts_at;
    }

    public function seatsAvailable(): int
    {
        return app(SeatCapacityService::class)->numbers($this)['free'];
    }
}
