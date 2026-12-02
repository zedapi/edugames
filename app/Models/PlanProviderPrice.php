<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use InvalidArgumentException;

/**
 * @property int $id
 * @property int $plan_id
 * @property string $provider_code
 * @property int $markup_minor
 * @property int|null $price_minor
 * @property string|null $currency
 * @property string $store_key
 * @property string $provider_variant_id
 * @property-read Plan $plan
 */
class PlanProviderPrice extends Model
{
    public const CURRENCIES = ['UZS', 'USD'];

    public const DEFAULT_STORE_KEY = 'default';

    /**
     * Only this rail may carry a non-soum absolute price: its adapter is the one that
     * asserts the intent's currency against the store it sends `custom_price` to. Every
     * other rail bills soum from the same integer, so a dollar figure there would be
     * charged as tiyin — 4.99 soum for a $4.99 plan.
     */
    public const FOREIGN_CURRENCY_PROVIDERS = ['lemon_squeezy'];

    /**
     * A half-written absolute price is the one state that must never reach a checkout: the
     * rail would fall back to the domestic amount on an international card, or send a soum
     * figure to a dollar store.
     */
    protected static function booted(): void
    {
        static::saving(static fn (self $price) => $price->validateForWrite());
    }

    public function validateForWrite(): void
    {
        $currency = strtoupper(trim((string) $this->currency));
        $this->currency = $currency === '' ? null : $currency;
        $this->store_key = trim((string) $this->store_key) ?: self::DEFAULT_STORE_KEY;

        if ($this->currency !== null && ! in_array($this->currency, self::CURRENCIES, true)) {
            throw new InvalidArgumentException('A provider price carries UZS or USD; '.$this->currency.' is not a configured currency.');
        }

        if (($this->price_minor === null) !== ($this->currency === null)) {
            throw new InvalidArgumentException('A provider price needs both an absolute amount and its currency, or neither.');
        }

        if ($this->price_minor !== null && (int) $this->price_minor <= 0) {
            throw new InvalidArgumentException('An absolute provider price is a positive amount.');
        }

        if ($this->currency !== null
            && $this->currency !== 'UZS'
            && ! in_array(strtolower(trim((string) $this->provider_code)), self::FOREIGN_CURRENCY_PROVIDERS, true)) {
            throw new InvalidArgumentException('Only the international card rail carries a non-soum price; '.$this->provider_code.' bills soum.');
        }
    }

    protected $fillable = [
        'plan_id',
        'provider_code',
        'markup_minor',
        'price_minor',
        'currency',
        'store_key',
        'provider_variant_id',
    ];

    protected function casts(): array
    {
        return [
            'plan_id' => 'integer',
            'markup_minor' => 'integer',
            'price_minor' => 'integer',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public static function forPlan(int $planId, string $providerCode): ?self
    {
        if ($planId <= 0) {
            return null;
        }

        return static::query()
            ->where('plan_id', $planId)
            ->where('provider_code', strtolower(trim($providerCode)))
            ->first();
    }
}
