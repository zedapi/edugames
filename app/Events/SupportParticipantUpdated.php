<?php

namespace App\Events;

use App\Models\SupportMessage;
use App\Models\SupportParticipant;
use App\Models\SupportTicket;
use App\Services\Support\SupportTicketService;
use Illuminate\Broadcasting\PrivateChannel;
use Illuminate\Contracts\Broadcasting\ShouldBroadcastNow;
use Illuminate\Contracts\Broadcasting\ShouldRescue;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Queue\SerializesModels;

class SupportParticipantUpdated implements ShouldBroadcastNow, ShouldDispatchAfterCommit, ShouldRescue
{
    use SerializesModels;

    public function __construct(
        private readonly int $ticketId,
        private readonly int $participantId,
    ) {}

    public function broadcastOn(): PrivateChannel
    {
        $ticket = SupportTicket::query()->findOrFail($this->ticketId);

        return new PrivateChannel('support.ticket.'.$ticket->public_id);
    }

    public function broadcastAs(): string
    {
        return 'support.participant.updated';
    }

    public function broadcastWith(): array
    {
        $participant = SupportParticipant::query()
            ->with(['ticket', 'user.profile.avatar'])
            ->findOrFail($this->participantId);
        $includePresence = $participant->role === SupportMessage::ROLE_USER;

        return [
            'participant' => app(SupportTicketService::class)
                ->presentParticipant($participant, $includePresence),
        ];
    }
}
