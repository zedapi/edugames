<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class BrowserPushSubscription extends Model
{
    protected $fillable = [
        'user_id',
        'user_device_id',
        'endpoint_hash',
        'endpoint',
        'public_key',
        'auth_token',
        'content_encoding',
        'locale',
        'user_agent',
        'expires_at',
        'last_seen_at',
        'last_used_at',
        'last_success_at',
        'last_failure_at',
        'failure_reason',
        'revoked_at',
    ];

    /** Anyone holding the endpoint and its two keys can push to that browser. */
    protected $hidden = [
        'endpoint',
        'endpoint_hash',
        'public_key',
        'auth_token',
        'user_agent',
    ];

    protected function casts(): array
    {
        return [
            'expires_at' => 'datetime',
            'last_seen_at' => 'datetime',
            'last_used_at' => 'datetime',
            'last_success_at' => 'datetime',
            'last_failure_at' => 'datetime',
            'revoked_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function scopeActive(Builder $query): Builder
    {
        return $query->whereNull('revoked_at');
    }
}
