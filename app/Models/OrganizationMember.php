<?php

namespace App\Models;

use App\Enums\OrganizationRole;
use App\Enums\OrganizationSubscriptionStatus;
use App\Enums\SeatStatus;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $organization_id
 * @property int $user_id
 * @property int|null $held_seat_user_id
 * @property OrganizationRole $role
 * @property string|null $job_title
 * @property SeatStatus $seat_status
 * @property int|null $subscription_id
 * @property string $joined_via
 * @property int|null $invited_by_user_id
 * @property \Illuminate\Support\Carbon|null $seat_activated_at
 * @property \Illuminate\Support\Carbon|null $seat_released_at
 * @property string|null $seat_released_reason
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read Organization|null $organization
 * @property-read User|null $user
 * @property-read Subscription|null $subscription
 */
class OrganizationMember extends Model
{
    public const RELEASE_ADMIN_REMOVED = 'admin_removed';

    public const RELEASE_MEMBER_LEFT = 'member_left';

    public const RELEASE_LICENCE_EXPIRED = 'licence_expired';

    public const RELEASE_LICENCE_REVERSED = 'licence_reversed';

    public const RELEASE_EXPIRED_WHILE_SUSPENDED = 'expired_while_suspended';

    protected $fillable = [
        'organization_id',
        'user_id',
        'held_seat_user_id',
        'role',
        'job_title',
        'seat_status',
        'subscription_id',
        'joined_via',
        'invited_by_user_id',
        'seat_activated_at',
        'seat_released_at',
        'seat_released_reason',
    ];

    protected function casts(): array
    {
        return [
            'organization_id' => 'integer',
            'user_id' => 'integer',
            'held_seat_user_id' => 'integer',
            'role' => OrganizationRole::class,
            'seat_status' => SeatStatus::class,
            'subscription_id' => 'integer',
            'invited_by_user_id' => 'integer',
            'seat_activated_at' => 'datetime',
            'seat_released_at' => 'datetime',
        ];
    }

    public function organization(): BelongsTo
    {
        return $this->belongsTo(Organization::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    /**
     * A join request and a pending invite both create the membership row before the
     * seat exists, so the bare row is not access. The console follows a seat that is
     * actually held, or a management role that outlives its seat. A closed school
     * gives neither.
     *
     * @param  Builder<self>  $query
     */
    public function scopeWithConsoleAccess(Builder $query): void
    {
        $query->whereHas('organization', function (Builder $organization): void {
            $organization->where('status', '!=', Organization::STATUS_CLOSED);
        });

        $query->where(function (Builder $scoped): void {
            $scoped->whereIn('seat_status', SeatStatus::seatConsumingValues())
                ->orWhereIn('role', OrganizationRole::managerValues());
        });
    }

    /**
     * The one selector every console surface resolves through. Reads and mutations
     * ordering the memberships differently is how a page renders one school while
     * its own forms invite, charge and remove against another. A school whose licence
     * works comes before one that was never paid.
     *
     * @param  Builder<self>  $query
     */
    public function scopeForConsole(Builder $query, ?int $userId): void
    {
        $managers = OrganizationRole::managerValues();

        $query->where('user_id', $userId)
            ->withConsoleAccess()
            ->orderByDesc(OrganizationSubscription::query()
                ->selectRaw('COUNT(*) > 0')
                ->whereColumn('organization_subscriptions.organization_id', 'organization_members.organization_id')
                ->whereIn('status', OrganizationSubscriptionStatus::accessGrantingValues())
                ->where('current_period_ends_at', '>', now()))
            ->orderByRaw(
                'CASE WHEN role IN ('.implode(', ', array_fill(0, count($managers), '?')).') THEN 0 ELSE 1 END',
                $managers,
            )
            ->orderByRaw('CASE WHEN held_seat_user_id IS NULL THEN 1 ELSE 0 END')
            ->orderBy('id');
    }

    public function managesOrganization(): bool
    {
        return OrganizationRole::normalize($this->role)->managesOrganization();
    }

    public function hasConsoleAccess(): bool
    {
        return $this->consumesSeat() || $this->managesOrganization();
    }

    public function consumesSeat(): bool
    {
        return SeatStatus::normalize($this->seat_status)->consumesSeat();
    }

    /**
     * A teacher only receives team entitlement while the seat is live; every other
     * seat-consuming state leaves them on the free tier.
     */
    public function hasLiveSeat(): bool
    {
        return SeatStatus::normalize($this->seat_status) === SeatStatus::Active;
    }

    public function endedWithLicence(): bool
    {
        return SeatStatus::normalize($this->seat_status) === SeatStatus::Removed
            && in_array($this->seat_released_reason, [self::RELEASE_LICENCE_EXPIRED, self::RELEASE_LICENCE_REVERSED], true);
    }

    public function expiredWhileSuspended(): bool
    {
        return SeatStatus::normalize($this->seat_status) === SeatStatus::Removed
            && $this->seat_released_reason === self::RELEASE_EXPIRED_WHILE_SUSPENDED;
    }

    public function awaitsResume(): bool
    {
        return SeatStatus::normalize($this->seat_status) === SeatStatus::Suspended
            || $this->expiredWhileSuspended();
    }
}
