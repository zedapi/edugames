<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property string $document
 * @property string $version
 * @property string|null $consent_event_id
 * @property string|null $content_hash
 * @property \Illuminate\Support\Carbon $accepted_at
 * @property string $accepted_via
 * @property string $locale
 * @property string|null $ip
 * @property string|null $user_agent
 * @property \Illuminate\Support\Carbon|null $withdrawn_at
 */
class UserConsent extends Model
{
    protected $fillable = [
        'user_id',
        'document',
        'version',
        'consent_event_id',
        'content_hash',
        'accepted_at',
        'accepted_via',
        'locale',
        'ip',
        'user_agent',
        'withdrawn_at',
    ];

    protected function casts(): array
    {
        return [
            'user_id' => 'integer',
            'accepted_at' => 'datetime',
            'withdrawn_at' => 'datetime',
        ];
    }

    /**
     * @return BelongsTo<User, $this>
     */
    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
