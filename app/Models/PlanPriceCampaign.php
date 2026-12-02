<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * A launch campaign restores an earlier amount for the buyers inside a live hold. It is a
 * price, not a discount code: `amount_minor` is the reduction taken off the plan's base
 * price before any provider markup, and it never reaches a renewal through the quote.
 *
 * @property int $id
 * @property int $plan_id
 * @property string $name
 * @property int $amount_minor
 * @property \Illuminate\Support\Carbon|null $starts_at
 * @property \Illuminate\Support\Carbon|null $ends_at
 * @property int $hold_minutes
 * @property bool $is_active
 * @property-read Plan $plan
 */
class PlanPriceCampaign extends Model
{
    public const DEFAULT_HOLD_MINUTES = 10;

    protected $fillable = [
        'plan_id',
        'name',
        'amount_minor',
        'starts_at',
        'ends_at',
        'hold_minutes',
        'is_active',
    ];

    protected function casts(): array
    {
        return [
            'plan_id' => 'integer',
            'amount_minor' => 'integer',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'hold_minutes' => 'integer',
            'is_active' => 'boolean',
        ];
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function holds(): HasMany
    {
        return $this->hasMany(PlanPriceCampaignHold::class, 'campaign_id');
    }

    public function scopeLiveAt(Builder $query, \DateTimeInterface $moment): Builder
    {
        return $query
            ->where('is_active', true)
            ->where('amount_minor', '>', 0)
            ->where(fn (Builder $started) => $started->whereNull('starts_at')->orWhere('starts_at', '<=', $moment))
            ->where(fn (Builder $running) => $running->whereNull('ends_at')->orWhere('ends_at', '>', $moment));
    }

    public function holdMinutes(): int
    {
        return max(1, (int) ($this->hold_minutes ?: self::DEFAULT_HOLD_MINUTES));
    }

    public function overlaps(?\DateTimeInterface $startsAt, ?\DateTimeInterface $endsAt): bool
    {
        $thisStart = $this->starts_at?->getTimestamp();
        $thisEnd = $this->ends_at?->getTimestamp();
        $otherStart = $startsAt?->getTimestamp();
        $otherEnd = $endsAt?->getTimestamp();

        // An open end is the far future and an open start the far past, so two campaigns
        // that both omit a bound always overlap rather than reading as disjoint.
        return ($thisEnd === null || $otherStart === null || $thisEnd > $otherStart)
            && ($otherEnd === null || $thisStart === null || $otherEnd > $thisStart);
    }
}
