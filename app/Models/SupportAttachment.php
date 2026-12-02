<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $uuid
 * @property int $message_id
 * @property int $media_id
 * @property-read SupportMessage|null $message
 * @property-read MediaAsset|null $media
 */
class SupportAttachment extends Model
{
    protected $fillable = [
        'uuid',
        'message_id',
        'media_id',
    ];

    protected static function booted(): void
    {
        static::creating(function (self $attachment): void {
            if (! $attachment->uuid) {
                $attachment->uuid = (string) Str::uuid();
            }
        });
    }

    public function getRouteKeyName(): string
    {
        return 'uuid';
    }

    public function message(): BelongsTo
    {
        return $this->belongsTo(SupportMessage::class, 'message_id');
    }

    public function media(): BelongsTo
    {
        return $this->belongsTo(MediaAsset::class, 'media_id');
    }
}
