<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Str;

class SavedItemShareLink extends Model
{
    protected $fillable = [
        'uuid',
        'saved_item_id',
        'user_id',
        'token',
        'token_hash',
        'expires_at',
        'revoked_at',
        'last_accessed_at',
    ];

    protected $hidden = [
        'token',
        'token_hash',
    ];

    protected static function booted(): void
    {
        static::creating(function (SavedItemShareLink $link): void {
            if (! $link->uuid) {
                $link->uuid = (string) Str::uuid();
            }
        });
    }

    public function savedItem()
    {
        return $this->belongsTo(SavedItem::class);
    }

    public function user()
    {
        return $this->belongsTo(User::class);
    }

    protected function casts(): array
    {
        return [
            'token' => 'encrypted',
            'expires_at' => 'datetime',
            'revoked_at' => 'datetime',
            'last_accessed_at' => 'datetime',
        ];
    }
}
