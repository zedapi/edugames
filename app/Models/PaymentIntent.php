<?php

namespace App\Models;

use App\Support\PaymentCountryInheritance;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Casts\Attribute;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasOne;

/**
 * @property int $id
 * @property int $user_id
 * @property int|null $plan_id
 * @property int|null $subscription_id
 * @property int|null $organization_subscription_id
 * @property int|null $seats
 * @property int|null $provider_id
 * @property string $public_id
 * @property string $status
 * @property int $amount_minor
 * @property string $currency
 * @property array<string, mixed>|null $metadata
 * @property string|null $client_ip
 * @property array<string, mixed>|null $geoip_context
 * @property string|null $country_code
 * @property \Illuminate\Support\Carbon|null $expires_at
 * @property \Illuminate\Support\Carbon|null $confirmed_at
 * @property-read User $user
 * @property-read Plan|null $plan
 * @property-read Subscription|null $subscription
 * @property-read PaymentProvider|null $provider
 * @property-read Payment|null $payment
 */
class PaymentIntent extends Model
{
    public const UNSENT_RENEWAL_AFTER_MINUTES = 30;

    public const UNANSWERED_PURCHASE_AFTER_MINUTES = 30;

    protected $fillable = [
        'public_id',
        'user_id',
        'plan_id',
        'subscription_id',
        'organization_subscription_id',
        'seats',
        'provider_id',
        'amount_minor',
        'currency',
        'status',
        'metadata',
        'expires_at',
        'confirmed_at',
        'client_ip',
        'geoip_context',
        'country_code',
    ];

    protected function casts(): array
    {
        return [
            'amount_minor' => 'integer',
            'organization_subscription_id' => 'integer',
            'seats' => 'integer',
            'metadata' => 'array',
            'geoip_context' => 'array',
            'expires_at' => 'datetime',
            'confirmed_at' => 'datetime',
        ];
    }

    protected function countryCode(): Attribute
    {
        return Attribute::set(static fn (mixed $value): ?string => PaymentCountryInheritance::code($value));
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function subscription(): BelongsTo
    {
        return $this->belongsTo(Subscription::class);
    }

    public function organizationSubscription(): BelongsTo
    {
        return $this->belongsTo(OrganizationSubscription::class, 'organization_subscription_id');
    }

    public function provider(): BelongsTo
    {
        return $this->belongsTo(PaymentProvider::class, 'provider_id');
    }

    public function payment(): HasOne
    {
        return $this->hasOne(Payment::class);
    }

    /**
     * @param  Builder<PaymentIntent>  $query
     * @return Builder<PaymentIntent>
     */
    public function scopeChargeUnsettled(Builder $query): Builder
    {
        return $query->where(fn (Builder $unsettled) => $unsettled->where('metadata->charge_pending', true)
            ->orWhere(fn (Builder $sent) => $sent->unansweredCardPurchase()))
            ->where(fn (Builder $open) => $open->where('status', 'pending')
                ->orWhere(fn (Builder $expired) => $expired->where('status', 'expired')
                    ->where('expires_at', '>', now())));
    }

    /**
     * @param  Builder<PaymentIntent>  $query
     * @return Builder<PaymentIntent>
     */
    public function scopeUnresolvedRenewal(Builder $query): Builder
    {
        return $query->whereIn('status', ['pending', 'expired'])
            ->where('metadata->renewal_origin', true);
    }

    /**
     * @param  Builder<PaymentIntent>  $query
     * @return Builder<PaymentIntent>
     */
    public function scopeUnsentCardRenewal(Builder $query, CarbonInterface $now): Builder
    {
        return $query->unresolvedRenewal()
            ->whereIn('provider_id', PaymentProvider::query()->where('code', 'click_card')->select('id'))
            ->where(fn (Builder $unsent) => $unsent->whereNull('metadata->charge_pending')
                ->orWhere('metadata->charge_pending', false))
            ->where('created_at', '<', CarbonImmutable::instance($now)->subMinutes(self::UNSENT_RENEWAL_AFTER_MINUTES));
    }

    /**
     * @param  Builder<PaymentIntent>  $query
     * @return Builder<PaymentIntent>
     */
    public function scopeUnansweredCardPurchase(Builder $query): Builder
    {
        return $query->whereIn('status', ['pending', 'expired'])
            ->whereIn('provider_id', PaymentProvider::query()->where('code', 'click_card')->select('id'))
            ->whereNotNull('metadata->charge_attempted_at')
            ->whereNull('metadata->renewal_origin')
            ->where(fn (Builder $unanswered) => $unanswered->whereNull('metadata->charge_pending')
                ->orWhere('metadata->charge_pending', false));
    }

    /**
     * @param  Builder<PaymentIntent>  $query
     * @return Builder<PaymentIntent>
     */
    public function scopeOverdueCardPurchase(Builder $query, CarbonInterface $now): Builder
    {
        return $query->unansweredCardPurchase()
            ->where('created_at', '<', CarbonImmutable::instance($now)->subMinutes(self::UNANSWERED_PURCHASE_AFTER_MINUTES));
    }
}
