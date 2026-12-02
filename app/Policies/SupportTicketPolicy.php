<?php

namespace App\Policies;

use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;

class SupportTicketPolicy
{
    public function viewAny(User $user): bool
    {
        return $this->canViewSupportQueue($user);
    }

    public function view(User $user, SupportTicket $ticket): bool
    {
        return (int) $ticket->user_id === (int) $user->getKey()
            || $this->canViewSupportQueue($user);
    }

    public function create(User $user): bool
    {
        return ! $user->isBanned();
    }

    public function reply(User $user, SupportTicket $ticket): bool
    {
        if ($ticket->isClosed()) {
            return $user->hasAdminPermission(config('admin.permissions.support_reply'));
        }

        return (int) $ticket->user_id === (int) $user->getKey()
            || $user->hasAdminPermission(config('admin.permissions.support_reply'));
    }

    public function close(User $user, SupportTicket $ticket): bool
    {
        if ($ticket->isClosed()) {
            return false;
        }

        return $user->hasAdminPermission(config('admin.permissions.support_reply'));
    }

    public function assign(User $user, SupportTicket $ticket): bool
    {
        return $user->hasAdminPermission(config('admin.permissions.support_assign'));
    }

    public function reopen(User $user, SupportTicket $ticket): bool
    {
        return $ticket->isClosed()
            && $user->hasAdminPermission(config('admin.permissions.support_reply'));
    }

    public function delete(User $user, SupportTicket $ticket): bool
    {
        if ($user->hasAdminPermission(config('admin.permissions.support_reply'))) {
            return true;
        }

        return $ticket->isClosed()
            && (int) $ticket->user_id === (int) $user->getKey();
    }

    public function updateMessage(User $user, SupportTicket $ticket, SupportMessage $message): bool
    {
        if (! $this->messageBelongsToTicket($ticket, $message) || ! $this->view($user, $ticket)) {
            return false;
        }

        if ((int) $message->sender_id !== (int) $user->getKey()) {
            return false;
        }

        if ($user->hasAdminPermission(config('admin.permissions.support_reply'))) {
            return true;
        }

        return ! $ticket->isClosed()
            && (int) $ticket->user_id === (int) $user->getKey()
            && $message->sender_role === SupportMessage::ROLE_USER;
    }

    public function deleteMessage(User $user, SupportTicket $ticket, SupportMessage $message): bool
    {
        if (! $this->messageBelongsToTicket($ticket, $message) || ! $this->view($user, $ticket)) {
            return false;
        }

        if ($user->hasAdminPermission(config('admin.permissions.support_reply'))) {
            return true;
        }

        return (int) $message->sender_id === (int) $user->getKey()
            && ! $ticket->isClosed()
            && (int) $ticket->user_id === (int) $user->getKey()
            && $message->sender_role === SupportMessage::ROLE_USER;
    }

    private function canViewSupportQueue(User $user): bool
    {
        return $user->hasAdminPermission(config('admin.permissions.support_view'))
            || $user->hasAdminPermission(config('admin.permissions.support_reply'))
            || $user->hasAdminPermission(config('admin.permissions.support_assign'));
    }

    private function messageBelongsToTicket(SupportTicket $ticket, SupportMessage $message): bool
    {
        return (int) $message->ticket_id === (int) $ticket->getKey()
            && $message->type === SupportMessage::TYPE_MESSAGE
            && $message->deleted_at === null;
    }
}
