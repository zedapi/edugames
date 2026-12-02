<?php

namespace App\Events;

use App\Models\SupportMessage;
use App\Services\Support\SupportTicketService;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Queue\SerializesModels;

class SupportMessageUpdated implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    use SerializesModels;

    private ?SupportMessage $message = null;

    public function __construct(
        private readonly int $messageId,
        private readonly string $action,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('support.ticket.'.$this->message()->ticket->public_id);
    }

    public function broadcastAs(): string
    {
        return 'support.message.updated';
    }

    public function broadcastWith(): array
    {
        $service = app(SupportTicketService::class);
        $message = $this->message();

        return [
            'action' => $this->action,
            'message' => $service->presentMessage($message, 0),
            'ticket' => $service->presentTicket($message->ticket),
        ];
    }

    private function message(): SupportMessage
    {
        return $this->message ??= app(SupportTicketService::class)->findMessageForBroadcast($this->messageId, true);
    }
}
