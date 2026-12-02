<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\SoftDeletes;

/**
 * @property int $id
 * @property int $user_id
 * @property int|null $avatar_media_id
 * @property int|null $country_id
 * @property string|null $display_name
 * @property string|null $bio
 * @property array<string, mixed>|null $avatar_crop
 * @property \Illuminate\Support\Carbon|null $google_avatar_imported_at
 * @property-read User $user
 * @property-read MediaAsset|null $avatar
 * @property-read Country|null $country
 */
class Profile extends Model
{
    use SoftDeletes;

    protected $fillable = [
        'user_id',
        'avatar_media_id',
        'country_id',
        'display_name',
        'bio',
        'avatar_crop',
    ];

    protected function casts(): array
    {
        return [
            'avatar_crop' => 'array',
            'google_avatar_imported_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function avatar(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'avatar_media_id');
    }

    public function country(): BelongsTo
    {
        return $this->belongsTo(Country::class);
    }
}
