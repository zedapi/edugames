<?php

namespace App\Models;

use App\Events\UserNotificationsUpdated;
use App\Jobs\SendBrowserPushForRecipientJob;
use App\Jobs\SendTelegramForRecipientJob;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;

/**
 * @property int $id
 * @property int $notification_id
 * @property int $user_id
 * @property int|null $origin_user_device_id
 * @property bool $session_targeted
 * @property int|null $ticket_id
 * @property int|null $last_message_id
 * @property string|null $group_key
 * @property bool $is_delete
 * @property int $unread_count
 * @property \Illuminate\Support\Carbon|null $read_at
 * @property \Illuminate\Support\Carbon|null $created_at
 * @property \Illuminate\Support\Carbon|null $updated_at
 * @property-read Notification|null $notification
 * @property-read User|null $user
 */
class NotificationRecipient extends Model
{
    public $timestamps = false;

    protected $fillable = [
        'notification_id',
        'user_id',
        'origin_user_device_id',
        'session_targeted',
        'group_key',
        'ticket_id',
        'last_message_id',
        'read_at',
        'unread_count',
        'is_delete',
        'created_at',
        'updated_at',
    ];

    protected function casts(): array
    {
        return [
            'read_at' => 'datetime',
            'unread_count' => 'integer',
            'is_delete' => 'boolean',
            'session_targeted' => 'boolean',
            'created_at' => 'datetime',
            'updated_at' => 'datetime',
        ];
    }

    protected static function booted(): void
    {
        static::created(function (self $recipient): void {
            $userId = (int) $recipient->user_id;
            $recipientId = (int) $recipient->getKey();

            if ($userId < 1 || $recipientId < 1) {
                return;
            }

            event(new UserNotificationsUpdated(
                $userId,
                UserNotificationsUpdated::ACTION_CREATED,
                $recipientId,
                excludedDeviceId: $recipient->origin_user_device_id
                    ? (int) $recipient->origin_user_device_id
                    : null,
                sessionTargeted: $recipient->hasSessionTargetedAudience(),
            ));

            SendBrowserPushForRecipientJob::dispatch($recipientId)->afterCommit();
            SendTelegramForRecipientJob::dispatch($recipientId)->afterCommit();
        });

        static::updated(function (self $recipient): void {
            $userId = (int) $recipient->user_id;
            $recipientId = (int) $recipient->getKey();

            if ($userId < 1 || $recipientId < 1 || ! $recipient->wasChanged('read_at') || $recipient->read_at === null) {
                return;
            }

            event(new UserNotificationsUpdated(
                $userId,
                UserNotificationsUpdated::ACTION_READ,
                $recipientId,
                excludedDeviceId: $recipient->origin_user_device_id
                    ? (int) $recipient->origin_user_device_id
                    : null,
                sessionTargeted: $recipient->hasSessionTargetedAudience(),
            ));
        });
    }

    public function hasSessionTargetedAudience(): bool
    {
        return $this->origin_user_device_id !== null || (bool) $this->session_targeted;
    }

    public function notification(): BelongsTo
    {
        return $this->belongsTo(Notification::class);
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function deliveryAttempts(): HasMany
    {
        return $this->hasMany(NotificationDeliveryAttempt::class);
    }
}
