<?php

namespace App\Models;

use App\Enums\OrganizationSubscriptionStatus;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasManyThrough;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property string $uuid
 * @property string $name
 * @property string $slug
 * @property int $owner_user_id
 * @property string $type
 * @property int|null $country_id
 * @property int|null $region_id
 * @property int|null $district_id
 * @property string $region_label
 * @property string $district_label
 * @property string $contact_phone
 * @property int|null $student_count
 * @property string|null $join_code
 * @property \Illuminate\Support\Carbon|null $join_code_expires_at
 * @property bool $join_requires_approval
 * @property string $status
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property \Illuminate\Support\Carbon|null $deleted_at
 * @property-read User|null $owner
 * @property-read OrganizationBillingProfile|null $billingProfile
 * @property-read OrganizationSubscription|null $activeLicence
 * @property-read \Illuminate\Database\Eloquent\Collection<int, OrganizationSubscription> $licences
 * @property-read \Illuminate\Database\Eloquent\Collection<int, OrganizationMember> $members
 * @property-read \Illuminate\Database\Eloquent\Collection<int, OrganizationInvite> $invites
 * @property-read \Illuminate\Database\Eloquent\Collection<int, OrganizationJoinRequest> $joinRequests
 * @property-read \Illuminate\Database\Eloquent\Collection<int, OrganizationInvoice> $invoices
 */
class Organization extends Model
{
    use SoftDeletes;

    public const STATUS_CLOSED = 'closed';

    protected $fillable = [
        'uuid',
        'name',
        'slug',
        'owner_user_id',
        'type',
        'country_id',
        'region_id',
        'district_id',
        'region_label',
        'district_label',
        'contact_phone',
        'student_count',
        'join_code',
        'join_code_expires_at',
        'join_requires_approval',
        'status',
    ];

    protected function casts(): array
    {
        return [
            'owner_user_id' => 'integer',
            'country_id' => 'integer',
            'region_id' => 'integer',
            'district_id' => 'integer',
            'student_count' => 'integer',
            'join_code_expires_at' => 'datetime',
            'join_requires_approval' => 'boolean',
        ];
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function owner(): BelongsTo
    {
        return $this->belongsTo(User::class, 'owner_user_id');
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }

    public function region(): BelongsTo
    {
        return $this->belongsTo(Region::class);
    }

    public function district(): BelongsTo
    {
        return $this->belongsTo(District::class);
    }

    public function billingProfile(): HasOne
    {
        return $this->hasOne(OrganizationBillingProfile::class);
    }

    public function licences(): HasMany
    {
        return $this->hasMany(OrganizationSubscription::class);
    }

    public function licenceEntries(): HasManyThrough
    {
        return $this->hasManyThrough(OrganizationLicenceEntry::class, OrganizationSubscription::class);
    }

    public function activeLicence(): HasOne
    {
        return $this->hasOne(OrganizationSubscription::class)
            ->whereNotNull('active_organization_id');
    }

    public function members(): HasMany
    {
        return $this->hasMany(OrganizationMember::class);
    }

    public function invites(): HasMany
    {
        return $this->hasMany(OrganizationInvite::class);
    }

    public function joinRequests(): HasMany
    {
        return $this->hasMany(OrganizationJoinRequest::class);
    }

    public function invoices(): HasMany
    {
        return $this->hasMany(OrganizationInvoice::class);
    }

    public function auditLogs(): HasMany
    {
        $relation = $this->hasMany(OrganizationAuditLog::class);
        $relation->latest('id');

        return $relation;
    }

    public function currentLicence(): ?OrganizationSubscription
    {
        $licence = $this->licences()
            ->with('plan')
            ->whereIn('status', OrganizationSubscriptionStatus::accessGrantingValues())
            ->orderByDesc('current_period_ends_at')
            ->orderByDesc('id')
            ->first();

        return $licence instanceof OrganizationSubscription ? $licence : null;
    }

    /**
     * The licence row whatever its state: a school whose licence ran out or waits for a
     * payment under review has no current one.
     */
    public function latestLicence(): ?OrganizationSubscription
    {
        $licence = $this->licences()->with('plan')->orderByDesc('id')->first();

        return $licence instanceof OrganizationSubscription ? $licence : null;
    }

    public function isSuspended(): bool
    {
        return $this->status === 'suspended' || $this->isClosed();
    }

    public function isClosed(): bool
    {
        return $this->status === self::STATUS_CLOSED;
    }
}
