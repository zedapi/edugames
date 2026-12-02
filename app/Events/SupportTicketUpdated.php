<?php

namespace App\Events;

use App\Models\SupportTicket;
use App\Services\Support\SupportTicketService;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Queue\SerializesModels;

class SupportTicketUpdated implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    use SerializesModels;

    private ?SupportTicket $ticket = null;

    public function __construct(
        private readonly int $ticketId,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        return new PrivateChannel('support.ticket.'.$this->ticket()->public_id);
    }

    public function broadcastAs(): string
    {
        return 'support.ticket.updated';
    }

    public function broadcastWith(): array
    {
        return [
            'ticket' => app(SupportTicketService::class)->presentTicket($this->ticket()),
        ];
    }

    private function ticket(): SupportTicket
    {
        return $this->ticket ??= SupportTicket::query()
            ->with(['assignedAdmin', 'closedBy'])
            ->findOrFail($this->ticketId);
    }
}
