<?php

namespace App\Models;

use App\Services\Lessons\LessonAccess;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Support\Facades\Cache;

/**
 * @property int $id
 * @property string $code
 * @property string $name
 * @property string|null $description
 * @property int $price_minor
 * @property string|null $currency
 * @property string|null $billing_period
 * @property int $duration_months
 * @property bool $is_active
 * @property bool $is_public
 * @property bool $is_recommended
 * @property bool $is_team
 * @property int $seat_min
 * @property int|null $seat_max
 * @property int $sort_order
 * @property-read \Illuminate\Database\Eloquent\Collection<int, PlanFeature> $features
 * @property-read \Illuminate\Database\Eloquent\Collection<int, PlanSeatPrice> $seatPrices
 */
class Plan extends Model
{
    public const PAID_PLANS_CACHE_KEY = 'billing.paid_plans';

    protected $fillable = [
        'code',
        'name',
        'description',
        'price_minor',
        'currency',
        'billing_period',
        'duration_months',
        'is_public',
        'is_active',
        'is_recommended',
        'is_team',
        'seat_min',
        'seat_max',
        'sort_order',
    ];

    protected function casts(): array
    {
        return [
            'price_minor' => 'integer',
            'duration_months' => 'integer',
            'is_public' => 'boolean',
            'is_active' => 'boolean',
            'is_recommended' => 'boolean',
            'is_team' => 'boolean',
            'seat_min' => 'integer',
            'seat_max' => 'integer',
            'sort_order' => 'integer',
        ];
    }

    /**
     * Checkout prices come from a cached catalog; a stale entry would quote and charge
     * a price the pricing page no longer shows, so every plan write drops it.
     */
    protected static function booted(): void
    {
        static::saved(static fn () => Cache::forget(self::PAID_PLANS_CACHE_KEY));
        static::deleted(static fn () => Cache::forget(self::PAID_PLANS_CACHE_KEY));
    }

    public function features(): HasMany
    {
        return $this->hasMany(PlanFeature::class);
    }

    /**
     * A feature_key that is no longer part of the catalog must never reach the
     * UI: a retired row stays in plan_features until the seeder prunes it.
     *
     * @return \Illuminate\Support\Collection<int, PlanFeature>
     */
    public function catalogFeatures(): \Illuminate\Support\Collection
    {
        $keys = self::catalogFeatureKeys();
        $order = (array) config('plans.feature_order', []);

        return $this->features
            ->filter(fn (PlanFeature $feature): bool => in_array($feature->feature_key, $keys, true))
            ->sortBy(fn (PlanFeature $feature): int => $order[$feature->feature_key] ?? 999)
            ->values();
    }

    /**
     * @return list<string>
     */
    public static function catalogFeatureKeys(): array
    {
        $hidden = config('edugames.lessons.enabled') ? [] : [LessonAccess::FEATURE_KEY];

        return array_values(array_diff((array) config('plans.feature_keys', []), $hidden));
    }

    public function seatPrices(): HasMany
    {
        $relation = $this->hasMany(PlanSeatPrice::class);
        $relation->orderBy('min_seats');

        return $relation;
    }

    public function promoCodes(): BelongsToMany
    {
        return $this->belongsToMany(PromoCode::class, 'promo_code_plan');
    }

    public function subscriptions(): HasMany
    {
        return $this->hasMany(Subscription::class);
    }

    public function paymentIntents(): HasMany
    {
        return $this->hasMany(PaymentIntent::class);
    }

    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    public function priceCampaigns(): HasMany
    {
        return $this->hasMany(PlanPriceCampaign::class);
    }

    public function premiumOfferCampaigns(): HasMany
    {
        return $this->hasMany(PremiumOfferCampaign::class);
    }

    public function premiumOffers(): HasMany
    {
        return $this->hasMany(PremiumOffer::class);
    }
}
