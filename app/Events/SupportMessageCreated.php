<?php

namespace App\Events;

use App\Models\SupportMessage;
use App\Services\Support\SupportTicketService;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Queue\SerializesModels;

class SupportMessageCreated implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    use SerializesModels;

    private ?SupportMessage $message = null;

    public function __construct(
        private readonly int $messageId,
        private readonly int $viewerId = 0,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('support.ticket.'.$this->message()->ticket->public_id);
    }

    public function broadcastAs(): string
    {
        return 'support.message.created';
    }

    public function broadcastWith(): array
    {
        $service = app(SupportTicketService::class);
        $message = $this->message();

        return [
            'message' => $service->presentMessage($message, $this->viewerId),
            'ticket' => $service->presentTicket($message->ticket),
        ];
    }

    private function message(): SupportMessage
    {
        return $this->message ??= app(SupportTicketService::class)->findMessageForBroadcast($this->messageId);
    }
}
