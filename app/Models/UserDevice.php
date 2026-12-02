<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/**
 * @property int $id
 * @property int $user_id
 * @property string|null $session_id
 * @property string|null $device_name
 * @property \Illuminate\Support\Carbon|null $signed_in_at
 * @property \Illuminate\Support\Carbon|null $last_used_at
 * @property \Illuminate\Support\Carbon|null $revoked_at
 */
class UserDevice extends Model
{
    protected $fillable = [
        'user_id',
        'session_id',
        'device_name',
        'user_agent_hash',
        'ip_hash',
        'signed_in_at',
        'last_used_at',
        'revoked_at',
    ];

    protected function casts(): array
    {
        return [
            'signed_in_at' => 'datetime',
            'last_used_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }
}
