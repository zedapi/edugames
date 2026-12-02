<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/**
 * @property-read User|null $user
 */
class SocialAccount extends Model
{
    protected $fillable = [
        'user_id',
        'provider',
        'provider_id',
        'email',
        'profile',
    ];

    /** The provider's own account identifier and the profile it returned are never client-facing. */
    protected $hidden = [
        'provider_id',
        'email',
        'profile',
    ];

    protected function casts(): array
    {
        return [
            'profile' => 'array',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }
}
