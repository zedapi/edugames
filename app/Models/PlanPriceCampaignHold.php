<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One buyer's ten-minute window on one campaign, for one Asia/Tashkent day. The row is
 * durable on purpose: a session or a cache entry would re-open the window after a logout
 * or a cache flush, and O-7 gives the buyer exactly one window per local day.
 *
 * @property int $id
 * @property int $user_id
 * @property int $campaign_id
 * @property \Illuminate\Support\Carbon $started_at
 * @property \Illuminate\Support\Carbon $expires_at
 * @property string $lapsed_on
 * @property-read PlanPriceCampaign $campaign
 */
class PlanPriceCampaignHold extends Model
{
    protected $fillable = [
        'user_id',
        'campaign_id',
        'started_at',
        'expires_at',
        'lapsed_on',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'campaign_id' => 'integer',
            'started_at' => 'datetime',
            'expires_at' => 'datetime',
            // Deliberately uncast: a date cast stores `Y-m-d 00:00:00`, and the lookup then has
            // to wrap the column in DATE() and cannot use the unique index this row relies on.
        ];
    }

    public function campaign(): BelongsTo
    {
        return $this->belongsTo(PlanPriceCampaign::class, 'campaign_id');
    }

    public function isLiveAt(\DateTimeInterface $moment): bool
    {
        return $this->expires_at->getTimestamp() > $moment->getTimestamp();
    }
}
