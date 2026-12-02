<?php

namespace App\Services\Support\Ai;

use App\Jobs\RunAiSupportAttempt;
use App\Models\AiSupportAttempt;
use App\Models\AiSupportSession;
use App\Models\SupportMessage;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Support\SupportTicketCreateOptions;
use App\Services\Support\SupportTicketService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class AiSupportOrchestrator
{
    public const FEEDBACK_HELPED = 'helped';

    public const FEEDBACK_NEED_ADMIN = 'need_admin';

    public function __construct(
        private readonly AiSupportRolloutRepository $rollout,
        private readonly AiSupportPrompt $prompt,
    ) {}

    /**
     * Inside the createTicket transaction. The `off` path writes nothing at all.
     */
    public function onTicketCreated(SupportTicket $ticket, SupportMessage $message, SupportTicketCreateOptions $options): void
    {
        if ($options->aiMode === SupportTicketCreateOptions::AI_MODE_OFF) {
            return;
        }

        $state = $this->rollout->current();
        $path = match ($options->aiMode) {
            SupportTicketCreateOptions::AI_MODE_LIVE => AiSupportSession::PATH_LIVE,
            SupportTicketCreateOptions::AI_MODE_SHADOW => AiSupportSession::PATH_SHADOW,
            default => AiSupportSession::PATH_HUMAN_ONLY,
        };
        $live = $path === AiSupportSession::PATH_LIVE;

        AiSupportSession::query()->create([
            'ticket_id' => $ticket->getKey(),
            'path' => $path,
            'state' => $path === AiSupportSession::PATH_HUMAN_ONLY ? AiSupportSession::STATE_HUMAN_OWNED : AiSupportSession::STATE_AI_ACTIVE,
            'turns' => $live ? 1 : 0,
            'opened_epoch' => $state->epoch,
            'terminal_reason' => $path === AiSupportSession::PATH_HUMAN_ONLY ? ($options->ineligibleReason ?? 'human_only') : null,
            'awaiting_ai_since' => $live ? now() : null,
        ]);

        if ($path !== AiSupportSession::PATH_HUMAN_ONLY) {
            $this->queueAttempt($ticket, $message, $live ? AiSupportAttempt::PURPOSE_LIVE : AiSupportAttempt::PURPOSE_SHADOW, $state->epoch);
        }
    }

    /**
     * The closed ReplyOptions table, evaluated under the ticket lock reply() already
     * holds. aiTurn and notifyStaff are never both true.
     */
    public function onUserReply(SupportTicket $ticket, SupportMessage $message, ?AiReplyContext $context): ReplyOptions
    {
        $context ??= AiReplyContext::ineligible('no_context');
        $session = $this->lockedSession($ticket);

        if (! $session instanceof AiSupportSession) {
            return ReplyOptions::staff();
        }

        if ($session->path === AiSupportSession::PATH_HUMAN_ONLY
            || in_array($session->state, [AiSupportSession::STATE_HUMAN_OWNED, AiSupportSession::STATE_CLOSED], true)) {
            $this->noticeHumanOwnedOnce($ticket, $session);

            return ReplyOptions::staff();
        }

        if ($session->state === AiSupportSession::STATE_RESOLVED_BY_AI) {
            $this->handoffLocked($ticket, $session, 'user_replied_after_resolution', $message);

            return ReplyOptions::handedOff();
        }

        if ($session->path === AiSupportSession::PATH_SHADOW) {
            if (! $context->eligible) {
                $this->transition($session, AiSupportSession::STATE_HUMAN_OWNED, (string) $context->ineligibleReason);

                return ReplyOptions::staff();
            }

            $this->queueAttempt($ticket, $message, AiSupportAttempt::PURPOSE_SHADOW, $this->rollout->current()->epoch);

            return ReplyOptions::shadow();
        }

        if (! $context->eligible) {
            $this->handoffLocked($ticket, $session, (string) $context->ineligibleReason, $message);

            return ReplyOptions::handedOff();
        }

        if ($session->turns >= AiSupportConfig::maxTurns()) {
            $this->handoffLocked($ticket, $session, 'max_turns', $message);

            return ReplyOptions::handedOff();
        }

        $session->forceFill([
            'turns' => $session->turns + 1,
            'awaiting_ai_since' => now(),
        ])->save();

        $this->queueAttempt($ticket, $message, AiSupportAttempt::PURPOSE_LIVE, $this->rollout->current()->epoch);

        return ReplyOptions::aiTurn();
    }

    /**
     * An edit or delete of the owner's message while the AI may still answer it hands
     * the ticket to staff deterministically; the in-flight attempt then
     * finds the session human-owned and writes nothing.
     */
    public function onMessageChanged(SupportTicket $ticket, SupportMessage $message): void
    {
        if ($message->type !== SupportMessage::TYPE_MESSAGE || $message->sender_role !== SupportMessage::ROLE_USER) {
            return;
        }

        $session = $this->lockedSession($ticket);

        if (! $session instanceof AiSupportSession || $session->state !== AiSupportSession::STATE_AI_ACTIVE) {
            return;
        }

        if ($session->path === AiSupportSession::PATH_LIVE) {
            $this->handoffLocked($ticket, $session, 'message_changed', $message);

            return;
        }

        $this->transition($session, AiSupportSession::STATE_HUMAN_OWNED, 'message_changed');
    }

    public function onStaffActivity(SupportTicket $ticket, string $reason): void
    {
        $session = $this->lockedSession($ticket);

        if ($session instanceof AiSupportSession && $session->state !== AiSupportSession::STATE_HUMAN_OWNED) {
            $this->transition($session, AiSupportSession::STATE_HUMAN_OWNED, $reason);
        }
    }

    public function onClosed(SupportTicket $ticket): void
    {
        $session = $this->lockedSession($ticket);

        if ($session instanceof AiSupportSession && $session->state !== AiSupportSession::STATE_CLOSED) {
            $this->transition($session, AiSupportSession::STATE_CLOSED, 'ticket_closed');
        }
    }

    /**
     * Opens its own transaction (savepoint when nested) and takes the ticket lock,
     * then the session lock, the order every writer of these rows follows.
     */
    public function handoff(int $ticketId, string $reason): void
    {
        DB::transaction(function () use ($ticketId, $reason): void {
            $ticket = SupportTicket::withTrashed()->lockForUpdate()->find($ticketId);

            if (! $ticket instanceof SupportTicket) {
                return;
            }

            $session = $this->lockedSession($ticket);

            if ($session instanceof AiSupportSession) {
                $this->handoffLocked($ticket, $session, $reason, null);
            }
        });
    }

    public function recordFeedback(SupportTicket $ticket, User $user, string $feedback): bool
    {
        return DB::transaction(function () use ($ticket, $feedback): bool {
            $ticket = SupportTicket::query()->lockForUpdate()->findOrFail($ticket->getKey());
            $session = $this->lockedSession($ticket);

            if (! $session instanceof AiSupportSession
                || $session->path !== AiSupportSession::PATH_LIVE
                || $session->state !== AiSupportSession::STATE_AI_ACTIVE
                || ! $this->lastVisibleIsAssistant($ticket)) {
                return false;
            }

            if ($feedback === self::FEEDBACK_HELPED) {
                $this->transition($session, AiSupportSession::STATE_RESOLVED_BY_AI, 'user_helped');
                app(SupportTicketService::class)->moveStatusForAi($ticket, SupportTicket::STATUS_RESOLVED);

                return true;
            }

            $this->handoffLocked($ticket, $session, 'user_requested', null);

            return true;
        });
    }

    /**
     * Read-only: whether the owner may answer the latest AI reply with the two buttons.
     * Costs no query while the feature is off.
     */
    public function feedbackAvailable(SupportTicket $ticket): bool
    {
        if (! AiSupportConfig::enabled()) {
            return false;
        }

        $session = AiSupportSession::query()->where('ticket_id', $ticket->getKey())->first();

        return $session instanceof AiSupportSession
            && $session->path === AiSupportSession::PATH_LIVE
            && $session->state === AiSupportSession::STATE_AI_ACTIVE
            && ! $ticket->isClosed()
            && $this->lastVisibleIsAssistant($ticket);
    }

    public function queueAttempt(SupportTicket $ticket, SupportMessage $message, string $purpose, int $epoch): ?AiSupportAttempt
    {
        $existing = AiSupportAttempt::query()
            ->where('message_id', $message->getKey())
            ->where('purpose', $purpose)
            ->exists();

        if ($existing) {
            return null;
        }

        $attempt = AiSupportAttempt::query()->create([
            'ticket_id' => $ticket->getKey(),
            'message_id' => $message->getKey(),
            'purpose' => $purpose,
            'agent_version' => $this->prompt->agentVersion(AiSupportConfig::primaryModel()),
            'rollout_epoch' => $epoch,
            'status' => AiSupportAttempt::STATUS_QUEUED,
        ]);

        RunAiSupportAttempt::dispatch((int) $attempt->getKey())->afterCommit();

        return $attempt;
    }

    /**
     * Caller holds the ticket lock. One state change, one "needs a person"
     * notification (notifyStaffOnce) and, on the live path, one notice to the user.
     */
    public function handoffLocked(SupportTicket $ticket, AiSupportSession $session, string $reason, ?SupportMessage $message): void
    {
        if (in_array($session->state, [AiSupportSession::STATE_HUMAN_OWNED, AiSupportSession::STATE_CLOSED], true)) {
            return;
        }

        if ($ticket->trashed() || $ticket->isClosed()) {
            $this->transition($session, AiSupportSession::STATE_CLOSED, 'ticket_closed');

            return;
        }

        $session->forceFill([
            'state' => AiSupportSession::STATE_HUMAN_OWNED,
            'terminal_reason' => mb_substr($reason, 0, 48),
            'handoff_at' => now(),
            'awaiting_ai_since' => null,
        ])->save();

        $tickets = app(SupportTicketService::class);
        $ticket->loadMissing('user');

        if ($session->path === AiSupportSession::PATH_LIVE) {
            $tickets->appendHandoffNotice($ticket, $this->handoffNotice($ticket));
        }

        $owner = $ticket->user ?? User::withTrashed()->find($ticket->user_id);

        if ($owner instanceof User) {
            $tickets->notifyStaffOnce($ticket, $message ?? $this->latestUserMessage($ticket), $owner);
        } else {
            Log::warning('ai_support.handoff_without_owner', ['ticket_id' => (int) $ticket->getKey()]);
        }

        Log::info('ai_support.handoff', ['ticket_id' => (int) $ticket->getKey(), 'reason' => $reason]);
    }

    public function lockedSession(SupportTicket $ticket): ?AiSupportSession
    {
        return AiSupportSession::query()
            ->where('ticket_id', $ticket->getKey())
            ->lockForUpdate()
            ->first();
    }

    public function latestUserMessage(SupportTicket $ticket): ?SupportMessage
    {
        return SupportMessage::query()
            ->where('ticket_id', $ticket->getKey())
            ->where('type', SupportMessage::TYPE_MESSAGE)
            ->where('sender_role', SupportMessage::ROLE_USER)
            ->whereNull('deleted_at')
            ->orderByDesc('id')
            ->first();
    }

    /**
     * Caller holds the ticket and session locks. The first owner message after an AI
     * handoff, before any staff reply, gets one notice that the AI has stopped.
     */
    private function noticeHumanOwnedOnce(SupportTicket $ticket, AiSupportSession $session): void
    {
        if ($session->path !== AiSupportSession::PATH_LIVE
            || $session->state !== AiSupportSession::STATE_HUMAN_OWNED
            || $session->handoff_at === null
            || $session->human_owned_notice_at !== null) {
            return;
        }

        $staffReplied = SupportMessage::query()
            ->where('ticket_id', $ticket->getKey())
            ->where('type', SupportMessage::TYPE_MESSAGE)
            ->whereIn('sender_role', [SupportMessage::ROLE_ADMIN, SupportMessage::ROLE_OPERATOR])
            ->whereNull('deleted_at')
            ->where('created_at', '>=', $session->handoff_at)
            ->exists();

        if ($staffReplied) {
            return;
        }

        $session->forceFill(['human_owned_notice_at' => now()])->save();

        $locale = (string) ($ticket->locale ?: app()->getLocale());

        app(SupportTicketService::class)->appendHandoffNotice(
            $ticket,
            (string) __('support.ai.human_owned_notice', ['number' => $ticket->number ?: $ticket->public_id], $locale),
        );
    }

    private function transition(AiSupportSession $session, string $state, string $reason): void
    {
        $session->forceFill([
            'state' => $state,
            'terminal_reason' => mb_substr($reason, 0, 48),
            'awaiting_ai_since' => null,
        ])->save();
    }

    private function lastVisibleIsAssistant(SupportTicket $ticket): bool
    {
        $last = SupportMessage::query()
            ->where('ticket_id', $ticket->getKey())
            ->where('type', SupportMessage::TYPE_MESSAGE)
            ->whereNull('deleted_at')
            ->orderByDesc('id')
            ->first();

        return $last instanceof SupportMessage && $last->isFromAssistant();
    }

    private function handoffNotice(SupportTicket $ticket): string
    {
        $locale = (string) ($ticket->locale ?: app()->getLocale());

        return (string) __('support.ai.handoff_notice', ['number' => $ticket->number ?: $ticket->public_id], $locale);
    }
}
