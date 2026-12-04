<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * One granted stage of the discount ladder, for one buyer. The percentage lives here and is
 * never read from the client; the single-use code the quote is taken with lives on the related
 * promo row and never reaches a response.
 *
 * @property int $id
 * @property string $public_id
 * @property int $user_id
 * @property int $campaign_id
 * @property int $plan_id
 * @property int $stage
 * @property int $attempt
 * @property int $discount_bps
 * @property int|null $promo_code_id
 * @property string $status
 * @property \Illuminate\Support\Carbon $granted_at
 * @property \Illuminate\Support\Carbon|null $first_shown_at
 * @property \Illuminate\Support\Carbon|null $dismissed_at
 * @property \Illuminate\Support\Carbon|null $clicked_at
 * @property \Illuminate\Support\Carbon $expires_at
 * @property int|null $payment_intent_id
 * @property \Illuminate\Support\Carbon|null $purchased_at
 * @property \Illuminate\Support\Carbon|null $next_stage_at
 * @property-read PremiumOfferCampaign $campaign
 * @property-read Plan $plan
 * @property-read PromoCode|null $promoCode
 * @property-read User|null $user
 */
class PremiumOffer extends Model
{
    public const STATUS_GRANTED = 'granted';

    public const STATUS_SHOWN = 'shown';

    public const STATUS_DISMISSED = 'dismissed';

    public const STATUS_CLICKED = 'clicked';

    public const STATUS_PURCHASED = 'purchased';

    public const STATUS_EXPIRED = 'expired';

    public const STATUS_REVOKED = 'revoked';

    /**
     * The ladder, in basis points, in order. Fixed rather than configurable: the locale files
     * key their strings on these exact percentages, so a fourth value would render its own key
     * on the buyer's screen.
     *
     * @var list<int>
     */
    public const LADDER_BPS = [3000, 5000, 7000];

    protected $fillable = [
        'public_id',
        'user_id',
        'campaign_id',
        'plan_id',
        'stage',
        'attempt',
        'discount_bps',
        'promo_code_id',
        'status',
        'granted_at',
        'first_shown_at',
        'dismissed_at',
        'clicked_at',
        'expires_at',
        'payment_intent_id',
        'purchased_at',
        'next_stage_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'campaign_id' => 'integer',
            'plan_id' => 'integer',
            'stage' => 'integer',
            'attempt' => 'integer',
            'discount_bps' => 'integer',
            'promo_code_id' => 'integer',
            'payment_intent_id' => 'integer',
            'granted_at' => 'datetime',
            'first_shown_at' => 'datetime',
            'dismissed_at' => 'datetime',
            'clicked_at' => 'datetime',
            'expires_at' => 'datetime',
            'purchased_at' => 'datetime',
            'next_stage_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(PremiumOfferCampaign::class, 'campaign_id');
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function promoCode(): BelongsTo
    {
        return $this->belongsTo(PromoCode::class, 'promo_code_id');
    }

    public function events(): HasMany
    {
        return $this->hasMany(PremiumOfferEvent::class, 'offer_id');
    }

    /**
     * The statuses an offer can still be displayed or redeemed from. `dismissed` is terminal
     * for the row: the next stage is a new row, never this one reopened.
     *
     * @return list<string>
     */
    public static function openStatuses(): array
    {
        return [self::STATUS_GRANTED, self::STATUS_SHOWN, self::STATUS_CLICKED];
    }

    public function scopeOpen(Builder $query): Builder
    {
        return $query->whereIn('status', self::openStatuses());
    }

    public function isOpenAt(\DateTimeInterface $moment): bool
    {
        return in_array($this->status, self::openStatuses(), true)
            && $this->expires_at->greaterThan($moment);
    }

    public function discountPercent(): int
    {
        return intdiv($this->discount_bps, 100);
    }

    public function isFinalStage(): bool
    {
        return $this->stage >= count(self::LADDER_BPS);
    }
}
