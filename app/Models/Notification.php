<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\MorphTo;
use Illuminate\Support\Str;

/**
 * @property int $id
 * @property string $uuid
 * @property string $sender_type
 * @property int|null $sender_id
 * @property string $type
 * @property string|null $title
 * @property string|null $message
 * @property array<string, mixed>|null $params
 * @property string|null $link
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property-read \Illuminate\Database\Eloquent\Collection<int, NotificationRecipient> $recipients
 */
class Notification extends Model
{
    public const SENDER_TYPE_SYSTEM = 'system';

    public $timestamps = false;

    protected $fillable = [
        'uuid',
        'sender_type',
        'sender_id',
        'type',
        'title',
        'message',
        'message_key',
        'params',
        'link',
        'is_broadcast',
        'created_at',
    ];

    protected function casts(): array
    {
        return [
            'params' => 'array',
            'is_broadcast' => 'boolean',
            'created_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::creating(function (self $notification): void {
            if (! $notification->uuid) {
                $notification->uuid = (string) Str::uuid();
            }

            if (blank($notification->sender_type) && ! $notification->sender_id) {
                $notification->sender_type = self::SENDER_TYPE_SYSTEM;
            }
        });
    }

    public function recipients(): HasMany
    {
        return $this->hasMany(NotificationRecipient::class);
    }

    public function sender(): MorphTo
    {
        if ($this->sender_id !== null) {
            return $this->morphTo();
        }

        $senderType = $this->getAttribute('sender_type');
        $this->setAttribute('sender_type', null);

        try {
            return $this->morphTo();
        } finally {
            $this->setAttribute('sender_type', $senderType);
        }
    }
}
