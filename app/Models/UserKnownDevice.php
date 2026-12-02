<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property int $id
 * @property int $user_id
 * @property string $fingerprint
 * @property string|null $recognition_hash
 * @property string|null $device_name
 * @property string|null $user_agent_hash
 * @property string|null $last_ip_hash
 * @property int|null $last_user_device_id
 * @property \Illuminate\Support\Carbon|null $first_seen_at
 * @property \Illuminate\Support\Carbon|null $last_seen_at
 */
class UserKnownDevice extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'user_id',
        'fingerprint',
        'recognition_hash',
        'device_name',
        'user_agent_hash',
        'last_ip_hash',
        'last_user_device_id',
        'first_seen_at',
        'last_seen_at',
    ];

    protected function casts(): array
    {
        return [
            'first_seen_at' => 'datetime',
            'last_seen_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
