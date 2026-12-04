<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * The buyer-level stop. Held here and not on a campaign row on purpose: a cooldown scoped to one
 * run would be walked past the moment a second campaign opened, and pruning that run's offers
 * would delete a cooldown that has not expired.
 *
 * @property int $id
 * @property int $user_id
 * @property \Illuminate\Support\Carbon|null $silenced_until
 * @property string $reason
 */
class PremiumOfferSuppression extends Model
{
    public const REASON_LADDER_REFUSED = 'ladder_refused';

    public const REASON_PURCHASED = 'purchased';

    protected $fillable = [
        'user_id',
        'silenced_until',
        'reason',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'silenced_until' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    /**
     * A purchase has no end date, so a null `silenced_until` silences for good.
     */
    public function silencesAt(\DateTimeInterface $moment): bool
    {
        return $this->silenced_until === null || $this->silenced_until->greaterThan($moment);
    }
}
