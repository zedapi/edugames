<?php

namespace App\Models;

use App\Enums\SubscriptionStatus;
use App\Services\Billing\FreeSubscriptionService;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $user_id
 * @property int|null $plan_id
 * @property int|null $organization_subscription_id
 * @property SubscriptionStatus $status
 * @property string $source
 * @property bool $legacy_unlimited_game_sets
 * @property int|null $granted_by_admin_id
 * @property int|null $renewal_amount_minor
 * @property string|null $price_currency
 * @property string|null $store_key
 * @property string|null $provider_variant_id
 * @property \Illuminate\Support\Carbon|null $current_period_starts_at
 * @property \Illuminate\Support\Carbon|null $current_period_ends_at
 * @property \Illuminate\Support\Carbon|null $starts_at
 * @property \Illuminate\Support\Carbon|null $ends_at
 * @property \Illuminate\Support\Carbon|null $cancelled_at
 * @property bool $cancel_at_period_end
 * @property \Illuminate\Support\Carbon|null $cancel_requested_at
 * @property string|null $cancellation_reason
 * @property \Illuminate\Support\Carbon|null $provider_cancel_requested_at
 * @property \Illuminate\Support\Carbon|null $provider_cancel_confirmed_at
 * @property string|null $renewal_claimed_period
 * @property \Illuminate\Support\Carbon|null $renewal_claimed_at
 * @property string|null $provider_subscription_id
 * @property string|null $provider_customer_id
 * @property \Illuminate\Support\Carbon|null $renews_at
 * @property \Illuminate\Support\Carbon|null $provider_state_updated_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read User|null $user
 * @property-read Plan|null $plan
 */
class Subscription extends Model
{
    public const RENEWAL_ORGANIZATION = 'organization';

    public const RENEWAL_PROVIDER_RENEWING = 'provider_renewing';

    public const RENEWAL_PROVIDER_ENDING = 'provider_ending';

    public const RENEWAL_CARD_AUTO = 'card_auto';

    public const RENEWAL_MANUAL = 'manual';

    public const PROVIDER_SUSPENDED_REASON = 'provider_suspended';

    public const PROVIDER_DUPLICATE_REASON = 'provider_duplicate_purchase';

    public const PROVIDER_CLOSED_ACCOUNT_REASON = 'provider_closed_account';

    public const PROVIDER_UNLINKED_REASON = 'provider_unlinked_subscription';

    public const PROVIDER_HELD_REASONS = [self::PROVIDER_DUPLICATE_REASON, self::PROVIDER_CLOSED_ACCOUNT_REASON, self::PROVIDER_UNLINKED_REASON];

    protected $fillable = [
        'user_id',
        'plan_id',
        'organization_subscription_id',
        'status',
        'source',
        'legacy_unlimited_game_sets',
        'granted_by_admin_id',
        'current_period_starts_at',
        'current_period_ends_at',
        'starts_at',
        'ends_at',
        'cancelled_at',
        'cancel_at_period_end',
        'cancel_requested_at',
        'cancellation_reason',
        'auto_renew',
        'payment_method_id',
        'renewal_amount_minor',
        'price_currency',
        'store_key',
        'provider_variant_id',
        'auto_renew_failures',
        'auto_renew_last_attempt_at',
        'provider_subscription_id',
        'provider_customer_id',
        'renews_at',
        'provider_state_updated_at',
    ];

    protected function casts(): array
    {
        return [
            'status' => SubscriptionStatus::class,
            'organization_subscription_id' => 'integer',
            'legacy_unlimited_game_sets' => 'boolean',
            'current_period_starts_at' => 'datetime',
            'current_period_ends_at' => 'datetime',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'cancel_at_period_end' => 'boolean',
            'cancel_requested_at' => 'datetime',
            'provider_cancel_requested_at' => 'datetime',
            'provider_cancel_confirmed_at' => 'datetime',
            'auto_renew' => 'boolean',
            'renewal_amount_minor' => 'integer',
            'auto_renew_failures' => 'integer',
            'auto_renew_last_attempt_at' => 'datetime',
            'renewal_claimed_at' => 'datetime',
            'renews_at' => 'datetime',
            'provider_state_updated_at' => 'datetime',
        ];
    }

    /**
     * `''` is an absence to `isProviderManaged()` but a value to the unique index, so two
     * empty writes would collide on a constraint that exists for provider-managed rows.
     *
     * @return Attribute<string|null, string|null>
     */
    protected function providerSubscriptionId(): Attribute
    {
        return Attribute::make(
            set: fn (mixed $value): ?string => trim((string) $value) !== '' ? trim((string) $value) : null,
        );
    }

    public function hasStatus(SubscriptionStatus|string $status): bool
    {
        return $this->status === SubscriptionStatus::normalize($status);
    }

    public function statusValue(): string
    {
        return SubscriptionStatus::normalize($this->status)->value;
    }

    /**
     * Legacy-imported rows keep their period only in ends_at, with
     * current_period_ends_at null; every period-sensitive read goes through
     * this fallback so the two shapes stay equivalent.
     */
    public function effectivePeriodEndsAt(): ?\Illuminate\Support\Carbon
    {
        return $this->current_period_ends_at ?? $this->ends_at;
    }

    public function grantsAccess(): bool
    {
        return SubscriptionStatus::normalize($this->status)->grantsAccess();
    }

    /**
     * The durable key of a merchant-of-record rail. It is written only by the
     * provider webhook, so its presence is what tells a provider-managed
     * subscription from a locally charged one.
     */
    public function isProviderManaged(): bool
    {
        return trim((string) $this->provider_subscription_id) !== '';
    }

    public function isProviderHeld(): bool
    {
        return in_array($this->cancellation_reason, self::PROVIDER_HELD_REASONS, true);
    }

    public function renewsWithProvider(): bool
    {
        return $this->isProviderManaged()
            && (bool) $this->auto_renew
            && ! (bool) $this->cancel_at_period_end;
    }

    /**
     * Which authority renews this row, as one value the admin surfaces read. It is
     * derived from {@see renewsWithProvider()} rather than restated, so the panel can
     * never disagree with the guards that exclude a provider-renewing row from the
     * local scheduler and from a second checkout.
     */
    public function renewalState(): string
    {
        // A seat is renewed by the licence that pays for it, never by this row, so it is
        // read first: calling it "manual" would name an operator who cannot act on it.
        if ($this->isOrganizationSeat()) {
            return self::RENEWAL_ORGANIZATION;
        }

        if (! $this->isProviderManaged()) {
            return $this->auto_renew && $this->payment_method_id ? self::RENEWAL_CARD_AUTO : self::RENEWAL_MANUAL;
        }

        return $this->renewsWithProvider() ? self::RENEWAL_PROVIDER_RENEWING : self::RENEWAL_PROVIDER_ENDING;
    }

    /**
     * The complement of {@see scopeRenewingWithProvider()} inside the provider-managed
     * set: cancelled at the provider, paused, or lapsed, but still carrying the durable
     * key. These are the rows whose access stops on the stored period end.
     *
     * @param  Builder<Subscription>  $query
     * @return Builder<Subscription>
     */
    public function scopeEndingWithProvider(Builder $query): Builder
    {
        return $query->providerManaged()
            ->whereNot(fn (Builder $renewing): Builder => $renewing->renewingWithProvider());
    }

    /**
     * @param  Builder<Subscription>  $query
     * @return Builder<Subscription>
     */
    public function scopeOrganizationSeat(Builder $query): Builder
    {
        return $query->whereNotNull('organization_subscription_id');
    }

    /**
     * The rows this platform renews itself: neither the merchant of record nor an
     * organization licence is the authority. Mirrors {@see renewalState()}'s ordering, so
     * a seat is never counted here.
     *
     * @param  Builder<Subscription>  $query
     * @return Builder<Subscription>
     */
    public function scopeLocallyRenewed(Builder $query): Builder
    {
        return $query->whereNull('organization_subscription_id')
            ->whereNot(fn (Builder $provider): Builder => $provider->providerManaged());
    }

    /**
     * @param  Builder<Subscription>  $query
     * @return Builder<Subscription>
     */
    public function scopeInLocalQueue(Builder $query): Builder
    {
        return $query->locallyRenewed()
            ->whereIn('status', SubscriptionStatus::accessGrantingValues())
            ->whereHas('plan', fn (Builder $plan): Builder => $plan->where('code', '!=', FreeSubscriptionService::PLAN_CODE));
    }

    /**
     * @param  Builder<Subscription>  $query
     * @return Builder<Subscription>
     */
    public function scopeCardAutoRenewing(Builder $query): Builder
    {
        return $query->locallyRenewed()
            ->where('auto_renew', true)
            ->whereNotNull('payment_method_id');
    }

    /**
     * O-141: a saved-card renewal that failed is retried on the next daily sweeps, and offer §4 ends
     * the plan only when none succeeds, so the lapsed period keeps granting access while auto-renew
     * is still armed and the last retry — one day per remaining attempt — has not yet run. Reaching
     * the failure ceiling switches auto-renew off, which ends the grace with it. Every read that
     * decides a user's access ORs this in beside its own date branch; admin stacking queues a grant
     * behind such a row at now and moves its period end there, so the charge follows the grant.
     *
     * @param  Builder<Subscription>  $query
     * @return Builder<Subscription>
     */
    public function scopeInRenewalRetryGrace(Builder $query, \Carbon\CarbonInterface $now): Builder
    {
        $graceDays = max(0, (int) config('edugames.payments.click.recurring_max_failures', 4) - 1);

        return $query->where('auto_renew', true)
            ->whereNotNull('payment_method_id')
            ->whereNull('organization_subscription_id')
            ->whereNot(fn (Builder $provider): Builder => $provider->providerManaged())
            ->whereNotNull('current_period_ends_at')
            ->where('current_period_ends_at', '>=', \Carbon\CarbonImmutable::instance($now)->subDays($graceDays));
    }

    /**
     * @param  Builder<Subscription>  $query
     * @return Builder<Subscription>
     */
    public function scopeGrantingAt(Builder $query, \Carbon\CarbonInterface $at): Builder
    {
        return $query->whereIn('status', SubscriptionStatus::accessGrantingValues())
            ->where(fn (Builder $started): Builder => $started->whereNull('current_period_starts_at')
                ->orWhere('current_period_starts_at', '<=', $at))
            ->where(fn (Builder $live): Builder => $live->where('current_period_ends_at', '>=', $at)
                ->orWhere(fn (Builder $legacy): Builder => $legacy->whereNull('current_period_ends_at')
                    ->where('ends_at', '>=', $at))
                ->orWhere(fn (Builder $grace): Builder => $grace->inRenewalRetryGrace($at)));
    }

    /**
     * @param  Builder<Subscription>  $query
     * @return Builder<Subscription>
     */
    public function scopeOutranksFreeAt(Builder $query, \Carbon\CarbonInterface $at): Builder
    {
        return $query->where(fn (Builder $rank): Builder => $rank
            ->whereDoesntHave('plan', fn (Builder $plan): Builder => $plan->where('code', FreeSubscriptionService::PLAN_CODE))
            ->orWhereNotExists(self::query()
                ->from('subscriptions as sibling')
                ->selectRaw('1')
                ->whereColumn('sibling.user_id', 'subscriptions.user_id')
                ->grantingAt($at)
                ->whereIn('plan_id', Plan::query()->where('code', '!=', FreeSubscriptionService::PLAN_CODE)->select('id'))
                ->toBase()));
    }

    /**
     * @param  Builder<Subscription>  $query
     * @return Builder<Subscription>
     */
    public function scopeHeldOrQueuedAt(Builder $query, \Carbon\CarbonInterface $at): Builder
    {
        return $query->whereIn('status', SubscriptionStatus::accessGrantingValues())
            ->where(fn (Builder $live): Builder => $live->where('current_period_ends_at', '>=', $at)
                ->orWhere(fn (Builder $legacy): Builder => $legacy->whereNull('current_period_ends_at')
                    ->where('ends_at', '>=', $at)));
    }

    /**
     * @param  Builder<Subscription>  $query
     * @return Builder<Subscription>
     */
    public function scopeProviderManaged(Builder $query): Builder
    {
        return $query->whereNotNull('provider_subscription_id')
            ->where('provider_subscription_id', '!=', '');
    }

    /**
     * The renewal authority is exactly one per subscription: while the provider
     * is the one renewing, no local sender and no local scheduler may claim the
     * same period. An unreadable cancel flag counts as still renewing, because
     * the permissive reading is the one that double-charges or lies to the buyer.
     *
     * @param  Builder<Subscription>  $query
     * @return Builder<Subscription>
     */
    public function scopeRenewingWithProvider(Builder $query): Builder
    {
        return $query->providerManaged()
            ->where('auto_renew', true)
            ->where(function (Builder $cancelling): void {
                $cancelling->where('cancel_at_period_end', false)
                    ->orWhereNull('cancel_at_period_end');
            });
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function organizationSubscription(): BelongsTo
    {
        return $this->belongsTo(OrganizationSubscription::class, 'organization_subscription_id');
    }

    public function isOrganizationSeat(): bool
    {
        return $this->organization_subscription_id !== null;
    }

    public function paymentMethod(): BelongsTo
    {
        return $this->belongsTo(PaymentMethod::class);
    }

    public function paymentIntents(): HasMany
    {
        return $this->hasMany(PaymentIntent::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }
}
