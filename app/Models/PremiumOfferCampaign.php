<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use RuntimeException;

/**
 * One run of the staged discount programme. The ladder it drives is fixed at 30/50/70 in
 * {@see \App\Services\Billing\PremiumOfferService}; this row carries the window, the gate and
 * the ceilings, not the percentages.
 *
 * @property int $id
 * @property string $key
 * @property int $plan_id
 * @property bool $is_active
 * @property \Illuminate\Support\Carbon|null $starts_at
 * @property \Illuminate\Support\Carbon|null $ends_at
 * @property int $rollout_percentage
 * @property string|null $rollout_salt
 * @property int $granted_cap
 * @property int $granted_count
 * @property int $offer_lifetime_hours
 * @property int $stage_gap_days
 * @property int $cooldown_days
 * @property int $min_charge_minor
 * @property-read Plan $plan
 */
class PremiumOfferCampaign extends Model
{
    protected $fillable = [
        'key',
        'plan_id',
        'is_active',
        'starts_at',
        'ends_at',
        'rollout_percentage',
        'rollout_salt',
        'granted_cap',
        'offer_lifetime_hours',
        'stage_gap_days',
        'cooldown_days',
        'min_charge_minor',
    ];

    protected function casts(): array
    {
        return [
            'plan_id' => 'integer',
            'is_active' => 'boolean',
            'starts_at' => 'datetime',
            'ends_at' => 'datetime',
            'rollout_percentage' => 'integer',
            'granted_cap' => 'integer',
            'granted_count' => 'integer',
            'offer_lifetime_hours' => 'integer',
            'stage_gap_days' => 'integer',
            'cooldown_days' => 'integer',
            'min_charge_minor' => 'integer',
        ];
    }

    protected static function booted(): void
    {
        static::saving(static function (self $campaign): void {
            // A re-drawn salt moves buyers between the arms a run has already measured, and no
            // recorded counter can be re-attributed afterwards. The admin form disables the
            // field; this refuses the write whatever reaches the model.
            if ($campaign->exists
                && $campaign->isDirty('rollout_salt')
                && $campaign->offers()->exists()) {
                throw new RuntimeException('The bucket salt is fixed once a campaign has granted an offer: changing it re-draws every arm already measured.');
            }
        });
    }

    public function plan(): BelongsTo
    {
        return $this->belongsTo(Plan::class);
    }

    public function offers(): HasMany
    {
        return $this->hasMany(PremiumOffer::class, 'campaign_id');
    }

    public function scopeLiveAt(Builder $query, \DateTimeInterface $moment): Builder
    {
        return $query
            ->where('is_active', true)
            ->where(fn (Builder $started) => $started->whereNull('starts_at')->orWhere('starts_at', '<=', $moment))
            ->where(fn (Builder $running) => $running->whereNull('ends_at')->orWhere('ends_at', '>', $moment));
    }

    public function isLiveAt(\DateTimeInterface $moment): bool
    {
        return $this->is_active
            && ($this->starts_at === null || $this->starts_at->lessThanOrEqualTo($moment))
            && ($this->ends_at === null || $this->ends_at->greaterThan($moment));
    }
}
