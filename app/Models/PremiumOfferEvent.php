<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * One row per offer per event kind. The unique pair is the de-duplication: the daily analytics
 * fold keys on actor, event and a context string, so it cannot tell one attempt from another
 * for the same buyer and stage.
 *
 * @property int $id
 * @property int $offer_id
 * @property string $event
 * @property \Illuminate\Support\Carbon $occurred_at
 */
class PremiumOfferEvent extends Model
{
    public const SHOWN = 'shown';

    public const DISMISSED = 'dismissed';

    public const CLICKED = 'clicked';

    public const PURCHASED = 'purchased';

    public $timestamps = false;

    protected $fillable = [
        'offer_id',
        'event',
        'occurred_at',
    ];

    protected function casts(): array
    {
        return [
            'offer_id' => 'integer',
            'occurred_at' => 'datetime',
        ];
    }

    public function offer(): BelongsTo
    {
        return $this->belongsTo(PremiumOffer::class, 'offer_id');
    }
}
