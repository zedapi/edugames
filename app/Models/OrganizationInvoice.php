<?php

namespace App\Models;

use App\Enums\OrganizationInvoiceStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property string $uuid
 * @property string $number
 * @property int $organization_id
 * @property int|null $organization_subscription_id
 * @property OrganizationInvoiceStatus $status
 * @property string $kind
 * @property int $seats
 * @property int|null $duration_months
 * @property int $unit_price_minor
 * @property int $subtotal_minor
 * @property int $vat_rate_bp
 * @property int $vat_minor
 * @property int $total_minor
 * @property string $currency
 * @property string|null $contract_number
 * @property \Illuminate\Support\Carbon|null $contract_signed_at
 * @property \Illuminate\Support\Carbon|null $issued_at
 * @property \Illuminate\Support\Carbon|null $due_at
 * @property \Illuminate\Support\Carbon|null $paid_at
 * @property int|null $paid_confirmed_by_admin_id
 * @property string|null $payment_reference
 * @property-read Organization|null $organization
 * @property-read OrganizationSubscription|null $licence
 */
class OrganizationInvoice extends Model
{
    public const KIND_NEW = 'new';

    public const KIND_SEAT_ADDITION = 'seat_addition';

    public const KIND_RENEWAL = 'renewal';

    protected $fillable = [
        'uuid',
        'number',
        'organization_id',
        'organization_subscription_id',
        'status',
        'kind',
        'seats',
        'duration_months',
        'unit_price_minor',
        'subtotal_minor',
        'vat_rate_bp',
        'vat_minor',
        'total_minor',
        'currency',
        'contract_number',
        'contract_signed_at',
        'issued_at',
        'due_at',
        'paid_at',
        'paid_confirmed_by_admin_id',
        'payment_reference',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'organization_subscription_id' => 'integer',
            'status' => OrganizationInvoiceStatus::class,
            'seats' => 'integer',
            'duration_months' => 'integer',
            'unit_price_minor' => 'integer',
            'subtotal_minor' => 'integer',
            'vat_rate_bp' => 'integer',
            'vat_minor' => 'integer',
            'total_minor' => 'integer',
            'contract_signed_at' => 'datetime',
            'issued_at' => 'datetime',
            'due_at' => 'datetime',
            'paid_at' => 'datetime',
            'paid_confirmed_by_admin_id' => 'integer',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function licence(): BelongsTo
    {
        return $this->belongsTo(OrganizationSubscription::class, 'organization_subscription_id');
    }

    public function isOverdue(): bool
    {
        return OrganizationInvoiceStatus::normalize($this->status) === OrganizationInvoiceStatus::Issued
            && $this->due_at !== null
            && $this->due_at->isPast();
    }
}
