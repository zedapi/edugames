<?php

namespace App\Events;

use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Queue\SerializesModels;

/**
 * Carries the status only: Reverb refuses a message over 10,000 bytes and a large topic
 * payload is expected to exceed it, so the client fetches the material from the poll URL.
 */
class AiMaterialAttemptUpdated implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    use SerializesModels;

    public function __construct(
        private readonly string $publicId,
        private readonly string $status,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('materials.attempt.'.$this->publicId);
    }

    public function broadcastAs(): string
    {
        return 'materials.attempt.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'attempt_id' => $this->publicId,
            'status' => $this->status,
        ];
    }
}
