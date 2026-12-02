<?php

namespace App\Events;

use App\Services\Notifications\NotificationService;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Queue\SerializesModels;

class UserNotificationsUpdated implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    use SerializesModels;

    public const ACTION_CREATED = 'created';

    public const ACTION_READ = 'read';

    public const ACTION_READ_ALL = 'read_all';

    public const ACTION_DELETED = 'deleted';

    public function __construct(
        private readonly int $userId,
        private readonly string $action,
        private readonly ?int $recipientId = null,
        private readonly array $notificationUuids = [],
        private readonly ?int $excludedDeviceId = null,
        private readonly bool $sessionTargeted = false,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('users.'.$this->userId.'.notifications');
    }

    public function broadcastAs(): string
    {
        return 'notifications.updated';
    }

    public function broadcastWith(): array
    {
        $notifications = app(NotificationService::class);

        $payload = [
            'action' => $this->action,
            'unreadCount' => $notifications->unreadCountByUserId($this->userId),
            'totalCount' => $notifications->totalCountByUserId($this->userId),
            'countsByDeviceId' => $notifications->audienceCountsByDeviceId($this->userId),
            'excludedDeviceId' => $this->excludedDeviceId,
            'sessionTargeted' => $this->sessionTargeted,
        ];

        if ($this->recipientId !== null && ($this->excludedDeviceId !== null || $this->sessionTargeted)) {
            $payload['targetDeviceIds'] = $notifications->targetDeviceIdsByRecipientId($this->recipientId);
        }

        if ($this->action === self::ACTION_CREATED && $this->recipientId !== null) {
            $payload['notification'] = $notifications->presentRecipientById($this->recipientId);
        }

        if ($this->action === self::ACTION_READ && $this->recipientId !== null) {
            $payload['notificationUuid'] = $notifications->notificationUuidByRecipientId($this->recipientId);
        }

        if ($this->action === self::ACTION_READ_ALL) {
            $payload['notificationUuids'] = $this->notificationUuids;
        }

        if ($this->action === self::ACTION_DELETED) {
            $payload['notificationUuid'] = $this->notificationUuids[0] ?? null;
        }

        return $payload;
    }
}
