<?php

namespace App\Services\Support;

use App\Events\SupportMessageCreated;
use App\Events\SupportMessageUpdated;
use App\Events\SupportParticipantUpdated;
use App\Events\SupportTicketUpdated;
use App\Events\UserNotificationsUpdated;
use App\Models\AiSupportSession;
use App\Models\MediaAsset;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\SupportAttachment;
use App\Models\SupportMessage;
use App\Models\SupportParticipant;
use App\Models\SupportTicket;
use App\Models\SupportTicketEvent;
use App\Models\User;
use App\Services\Media\CdnMediaRefused;
use App\Services\Media\ImageUploadService;
use App\Services\Media\MediaUploadService;
use App\Services\Security\MalwareScanner;
use App\Services\Support\Ai\AiReplyContext;
use App\Services\Support\Ai\AiSupportOrchestrator;
use App\Support\AdminSupport;
use App\Support\Localization;
use App\Support\MediaAssetReferences;
use App\Support\UploadPolicy;
use App\Support\UserProfileData;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Contracts\Pagination\LengthAwarePaginator;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection as EloquentCollection;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use RuntimeException;
use Throwable;

class SupportTicketService
{
    /**
     * @var array<int, \App\Models\User|null>
     */
    private array $viewerCache = [];

    public function __construct(
        private readonly MediaUploadService $mediaUploads,
        private readonly ImageUploadService $imageUploads,
        private readonly MalwareScanner $malwareScanner,
    ) {}

    public function indexQueryForUser(User $user, string $scope = 'mine'): Builder
    {
        if ($scope === 'assigned' && $this->canViewAssignedTickets($user)) {
            return SupportTicket::query()
                ->where('assigned_admin_id', $user->getKey());
        }

        if ($scope === 'all' && $this->canViewAssignedTickets($user)) {
            return SupportTicket::query()
                ->where(fn (Builder $query) => $query
                    ->forUser($user)
                    ->orWhere('assigned_admin_id', $user->getKey()));
        }

        return SupportTicket::query()
            ->forUser($user);
    }

    public function paginateForUser(User $user, ?string $status = null, string $scope = 'mine', int $perPage = 12): LengthAwarePaginator
    {
        return $this->indexQueryForUser($user, $scope)
            ->with(['participants', 'user.profile.avatar', 'assignedAdmin.profile.avatar'])
            ->when($status && in_array($status, SupportTicket::userStatuses(), true), fn ($query) => $query->where('status_key', SupportTicket::statusKey($status)))
            ->orderByDesc('last_message_at')
            ->orderByDesc('id')
            ->paginate($perPage)
            ->withQueryString();
    }

    public function createTicket(User $user, array $data, bool $allowSystemCategory = false, ?SupportTicketCreateOptions $options = null): SupportTicket
    {
        $options ??= SupportTicketCreateOptions::defaults($allowSystemCategory);
        $allowSystemCategory = $options->allowSystemCategory;

        $publicId = (string) Str::ulid();
        $media = $this->storeAttachments($publicId, $data['attachments'] ?? [], $user);

        return $this->saveWithMedia($media, function () use ($user, $data, $allowSystemCategory, $options, $publicId, $media): SupportTicket {
            $now = now();

            $ticket = SupportTicket::query()->create([
                'public_id' => $publicId,
                'number' => $this->generateTicketNumber(),
                'user_id' => $user->getKey(),
                'locale' => Localization::normalize(app()->getLocale()) ?? Localization::defaultLocale(),
                'source' => $options->source,
                'category' => $this->normalizeCategory(
                    (string) ($data['category'] ?? SupportTicket::CATEGORY_TECHNICAL),
                    $allowSystemCategory,
                ),
                'subject' => trim((string) $data['subject']),
                'status' => SupportTicket::STATUS_NEW,
                'last_message_at' => $now,
                'last_user_message_at' => $now,
            ]);

            $message = SupportMessage::query()->create([
                'ticket_id' => $ticket->getKey(),
                'sender_id' => $user->getKey(),
                'sender_role' => SupportMessage::ROLE_USER,
                'type' => SupportMessage::TYPE_MESSAGE,
                'message' => trim((string) $data['message']),
            ]);

            $this->attachMedia($message, $media);
            $this->markRead($user, $ticket, $message, SupportMessage::ROLE_USER);
            $this->recordStatusEvent($ticket, null, SupportTicket::STATUS_NEW, $user);
            $this->aiSupport()->onTicketCreated($ticket, $message, $options);

            if ($options->aiMode === SupportTicketCreateOptions::AI_MODE_OFF) {
                $this->notifyStaff($ticket, $message, $user, grouped: true);
            } elseif ($options->notifyStaff) {
                $this->notifyStaffOnce($ticket, $message, $user);
            }

            event(new SupportMessageCreated((int) $message->getKey()));

            return $ticket->fresh(['messages.sender', 'messages.attachments.media', 'participants']);
        });
    }

    public function reply(User $actor, SupportTicket $ticket, array $data, bool $asStaff = false, ?AiReplyContext $aiContext = null): SupportMessage
    {
        $this->assertStaffReplyAllowed($actor, $asStaff);
        $staffReply = $asStaff;

        if (! $ticket->canReceiveReplies() && ! ($ticket->isClosed() && $staffReply)) {
            throw ValidationException::withMessages([
                'message' => __('support.errors.closed_reply'),
            ]);
        }

        $media = $this->storeAttachments((string) $ticket->public_id, $data['attachments'] ?? [], $actor);

        return $this->saveWithMedia($media, function () use ($actor, $ticket, $data, $asStaff, $aiContext, $media): SupportMessage {
            $lockedTicketQuery = SupportTicket::query();
            $lockedTicketQuery->lockForUpdate();
            $ticket = $lockedTicketQuery->findOrFail($ticket->getKey());
            $this->assertStaffReplyAllowed($actor, $asStaff);
            $staffReply = $asStaff;

            if (! $ticket->canReceiveReplies() && ! ($ticket->isClosed() && $staffReply)) {
                throw ValidationException::withMessages([
                    'message' => __('support.errors.closed_reply'),
                ]);
            }

            $messageText = trim((string) ($data['message'] ?? ''));
            $attachments = $data['attachments'] ?? [];

            if ($messageText === '' && ! $this->hasAttachments($attachments)) {
                throw ValidationException::withMessages([
                    'message' => __('support.validation.message_required'),
                ]);
            }

            $now = now();
            $fromStatus = $ticket->status;
            $nextStatus = $staffReply ? SupportTicket::STATUS_ANSWERED : SupportTicket::STATUS_IN_REVIEW;
            $replyToId = $this->normalizeReplyToId($ticket, $data['reply_to_id'] ?? null);

            $message = SupportMessage::query()->create([
                'ticket_id' => $ticket->getKey(),
                'sender_id' => $actor->getKey(),
                'reply_to_id' => $replyToId,
                'sender_role' => $staffReply ? $this->staffRole($actor) : SupportMessage::ROLE_USER,
                'type' => SupportMessage::TYPE_MESSAGE,
                'message' => $messageText,
            ]);

            $this->attachMedia($message, $media);

            $ticket->forceFill([
                'status' => $nextStatus,
                'last_message_at' => $now,
                'last_user_message_at' => $staffReply ? $ticket->last_user_message_at : $now,
                'last_staff_message_at' => $staffReply ? $now : $ticket->last_staff_message_at,
                'resolved_at' => null,
                'closed_at' => null,
                'closed_by_id' => null,
            ])->save();

            if ($fromStatus !== $nextStatus) {
                $this->recordStatusEvent($ticket, $fromStatus, $nextStatus, $actor);
            }

            $this->markRead($actor, $ticket, $message, $staffReply ? $this->staffRole($actor) : SupportMessage::ROLE_USER);

            if ($staffReply) {
                $this->aiSupport()->onStaffActivity($ticket, 'staff_reply');
                $this->notifyTicketOwner($ticket, $message, $actor, grouped: true);
            } elseif ($this->aiSupport()->onUserReply($ticket, $message, $aiContext)->notifyStaff) {
                $this->notifyStaff($ticket, $message, $actor, grouped: true);
            }

            event(new SupportMessageCreated((int) $message->getKey()));

            return $message->fresh(['sender', 'attachments.media', 'replyTo.sender', 'ticket']);
        });
    }

    public function updateMessage(User $actor, SupportTicket $ticket, SupportMessage $message, string $body): SupportMessage
    {
        $message = $this->messageForTicket($ticket, $message);

        if (! $this->canEditMessage($actor, $message)) {
            throw ValidationException::withMessages([
                'message' => __('support.errors.message_edit_forbidden'),
            ]);
        }

        $body = trim($body);

        if ($body === '') {
            throw ValidationException::withMessages([
                'message' => __('support.validation.message_required'),
            ]);
        }

        return DB::transaction(function () use ($ticket, $message, $body): SupportMessage {
            SupportTicket::query()->lockForUpdate()->findOrFail($ticket->getKey());
            $message = SupportMessage::query()
                ->lockForUpdate()
                ->with(['ticket'])
                ->findOrFail($message->getKey());

            if ($message->deleted_at !== null) {
                throw ValidationException::withMessages([
                    'message' => __('support.errors.message_deleted'),
                ]);
            }

            $message->forceFill([
                'message' => $body,
                'edited_at' => now(),
            ])->save();

            $this->aiSupport()->onMessageChanged($message->ticket, $message);

            event(new SupportMessageUpdated((int) $message->getKey(), 'updated'));

            return $message->fresh(['sender', 'attachments.media', 'replyTo.sender', 'ticket']);
        });
    }

    public function deleteMessage(User $actor, SupportTicket $ticket, SupportMessage $message): SupportMessage
    {
        $message = $this->messageForTicket($ticket, $message);

        if (! $this->canDeleteMessage($actor, $message)) {
            throw ValidationException::withMessages([
                'message' => __('support.errors.message_delete_forbidden'),
            ]);
        }

        return DB::transaction(function () use ($actor, $ticket, $message): SupportMessage {
            SupportTicket::query()->lockForUpdate()->findOrFail($ticket->getKey());
            $message = SupportMessage::query()
                ->lockForUpdate()
                ->with(['ticket'])
                ->findOrFail($message->getKey());

            if ($message->deleted_at === null) {
                $message->forceFill([
                    'deleted_at' => now(),
                    'deleted_by_id' => $actor->getKey(),
                ])->save();

                $this->aiSupport()->onMessageChanged($message->ticket, $message);
            }

            event(new SupportMessageUpdated((int) $message->getKey(), 'deleted'));

            return $message->fresh(['sender', 'attachments.media', 'replyTo.sender', 'ticket']);
        });
    }

    public function close(User $actor, SupportTicket $ticket): SupportTicket
    {
        if ($ticket->isClosed()) {
            throw ValidationException::withMessages([
                'ticket' => __('support.errors.already_closed'),
            ]);
        }

        return DB::transaction(function () use ($actor, $ticket): SupportTicket {
            $lockedTicketQuery = SupportTicket::query();
            $lockedTicketQuery->lockForUpdate();
            $ticket = $lockedTicketQuery->findOrFail($ticket->getKey());

            if ($ticket->isClosed()) {
                throw ValidationException::withMessages([
                    'ticket' => __('support.errors.already_closed'),
                ]);
            }

            $fromStatus = $ticket->status;
            $now = now();

            $ticket->forceFill([
                'status' => SupportTicket::STATUS_CLOSED,
                'resolved_at' => $ticket->resolved_at ?: $now,
                'closed_at' => $now,
                'closed_by_id' => $actor->getKey(),
            ])->save();

            $this->recordStatusEvent($ticket, $fromStatus, SupportTicket::STATUS_CLOSED, $actor);
            $this->aiSupport()->onClosed($ticket);
            $this->notifyCloseCounterpart($ticket, $actor);

            event(new SupportTicketUpdated((int) $ticket->getKey()));

            return $ticket->fresh(['user', 'assignedAdmin', 'closedBy']);
        });
    }

    public function reopen(User $actor, SupportTicket $ticket): SupportTicket
    {
        if (! $ticket->isClosed()) {
            throw ValidationException::withMessages([
                'ticket' => __('support.errors.already_open'),
            ]);
        }

        return DB::transaction(function () use ($actor, $ticket): SupportTicket {
            $lockedTicketQuery = SupportTicket::query();
            $lockedTicketQuery->lockForUpdate();
            $ticket = $lockedTicketQuery->findOrFail($ticket->getKey());

            if (! $ticket->isClosed()) {
                throw ValidationException::withMessages([
                    'ticket' => __('support.errors.already_open'),
                ]);
            }

            $fromStatus = $ticket->status;

            $ticket->forceFill([
                'status' => SupportTicket::STATUS_IN_REVIEW,
                'resolved_at' => null,
                'closed_at' => null,
                'closed_by_id' => null,
            ])->save();

            $this->recordStatusEvent($ticket, $fromStatus, SupportTicket::STATUS_IN_REVIEW, $actor);
            $this->aiSupport()->onStaffActivity($ticket, 'reopened');

            event(new SupportTicketUpdated((int) $ticket->getKey()));

            return $ticket->fresh(['user', 'assignedAdmin', 'closedBy']);
        });
    }

    public function delete(User $actor, SupportTicket $ticket): void
    {
        if (! $actor->can('delete', $ticket)) {
            throw ValidationException::withMessages([
                'ticket' => __('support.errors.ticket_delete_forbidden'),
            ]);
        }

        DB::transaction(function () use ($ticket): void {
            $lockedTicketQuery = SupportTicket::query();
            $lockedTicketQuery->lockForUpdate();
            $ticket = $lockedTicketQuery->findOrFail($ticket->getKey());

            if ($ticket->trashed()) {
                return;
            }

            $this->aiSupport()->onClosed($ticket);
            $ticket->delete();
        });
    }

    public function assignTo(User $actor, SupportTicket $ticket, ?User $admin): SupportTicket
    {
        if (! $actor->hasAdminPermission(config('admin.permissions.support_assign'))) {
            throw ValidationException::withMessages([
                'assigned_admin_id' => __('support.errors.assignment_forbidden'),
            ]);
        }

        if ($admin && ! $this->canReceiveAssignments($admin)) {
            throw ValidationException::withMessages([
                'assigned_admin_id' => __('support.errors.invalid_assignee'),
            ]);
        }

        return DB::transaction(function () use ($actor, $ticket, $admin): SupportTicket {
            $lockedTicketQuery = SupportTicket::query();
            $lockedTicketQuery->lockForUpdate();
            $ticket = $lockedTicketQuery->findOrFail($ticket->getKey());
            $previousAdminId = $ticket->assigned_admin_id;

            $ticket->forceFill([
                'assigned_admin_id' => $admin?->getKey(),
            ])->save();

            SupportTicketEvent::query()->create([
                'ticket_id' => $ticket->getKey(),
                'actor_id' => $actor->getKey(),
                'kind' => SupportTicketEvent::KIND_ASSIGNMENT,
                'previous_admin_id' => $previousAdminId,
                'assigned_admin_id' => $admin?->getKey(),
                'created_at' => now(),
            ]);

            if ($admin) {
                $this->aiSupport()->onStaffActivity($ticket, 'assigned');
                SupportParticipant::query()->updateOrCreate([
                    'ticket_id' => $ticket->getKey(),
                    'user_id' => $admin->getKey(),
                ], [
                    'role' => $this->staffRole($admin),
                ]);
            }

            $this->notifyAssignedAdmin($ticket, $actor, $admin);
            event(new SupportTicketUpdated((int) $ticket->getKey()));

            return $ticket->fresh(['assignedAdmin.profile.avatar', 'participants.user.profile.avatar']);
        });
    }

    public function markRead(User $user, SupportTicket $ticket, ?SupportMessage $message = null, string $role = SupportMessage::ROLE_USER): void
    {
        $message ??= $this->latestTicketMessage($ticket);

        SupportParticipant::query()->updateOrCreate([
            'ticket_id' => $ticket->getKey(),
            'user_id' => $user->getKey(),
        ], [
            'role' => $role,
            'last_read_message_id' => $message?->getKey(),
            'last_read_at' => now(),
        ]);
    }

    /**
     * The viewer's own read pointer, read before markPresent() advances it, so a
     * reload can still place the unread divider where the last visit ended.
     */
    public function lastReadMessageIdFor(User $user, SupportTicket $ticket): int
    {
        return (int) (SupportParticipant::query()
            ->where('ticket_id', $ticket->getKey())
            ->where('user_id', $user->getKey())
            ->value('last_read_message_id') ?? 0);
    }

    public function markPresent(
        User $user,
        SupportTicket $ticket,
        ?SupportMessage $message = null,
        ?string $role = null,
        ?bool $typing = null,
        ?bool $active = null,
        ?bool $read = null,
        ?string $clientId = null,
    ): void {
        $message ??= $this->latestTicketMessage($ticket);
        $role ??= $this->participantRole($user, $ticket);
        $now = now();
        $ttlSeconds = $this->activePresenceTtlSeconds();
        $isActive = $active !== false;
        $participant = SupportParticipant::query()->where([
            'ticket_id' => $ticket->getKey(),
            'user_id' => $user->getKey(),
        ])->first();
        $snapshot = null;
        $normalizedClientId = $this->normalizePresenceClientId($clientId);

        if ($normalizedClientId !== null) {
            $snapshot = $this->syncPresenceSnapshot(
                $user,
                $ticket,
                $normalizedClientId,
                $participant,
                $message,
                $role,
                $typing,
                $isActive,
                $read === true,
                $now,
            );
        }

        $values = [
            'role' => $role,
        ];

        if (is_array($snapshot)) {
            $values['last_seen_at'] = $snapshot['last_seen_at']
                ?? ($isActive ? $now : ($participant?->last_seen_at ?: $now));
            $values['last_typing_at'] = $snapshot['last_typing_at'] ?? null;

            if (($snapshot['last_read_message_id'] ?? 0) > 0) {
                $values['last_read_message_id'] = (int) $snapshot['last_read_message_id'];
            } elseif ($read === true && $message?->getKey()) {
                $values['last_read_message_id'] = (int) $message->getKey();
            }

            if (($snapshot['last_read_at'] ?? null) instanceof CarbonInterface) {
                $values['last_read_at'] = $snapshot['last_read_at'];
            } elseif ($read === true) {
                $values['last_read_at'] = $now;
            }
        } else {
            $values['last_seen_at'] = $isActive ? $now : $now->copy()->subSeconds($ttlSeconds + 1);

            if ($typing !== null) {
                $values['last_typing_at'] = ($isActive && $typing) ? $now : null;
            } elseif (! $isActive) {
                $values['last_typing_at'] = null;
            }

            if ($read === true) {
                $values['last_read_message_id'] = $message?->getKey();
                $values['last_read_at'] = $now;
            }
        }

        $participant = SupportParticipant::query()->updateOrCreate([
            'ticket_id' => $ticket->getKey(),
            'user_id' => $user->getKey(),
        ], $values);

        if ($read === true) {
            $this->markTicketNotificationsRead($user, $ticket);
        }

        if ($role === SupportMessage::ROLE_USER) {
            event(new SupportParticipantUpdated((int) $ticket->getKey(), (int) $participant->getKey()));
        }
    }

    public function isActiveInTicket(User $user, SupportTicket $ticket, ?int $ttlSeconds = null): bool
    {
        $ttlSeconds = max($ttlSeconds ?? 0, $this->activePresenceTtlSeconds());
        $snapshot = $this->presenceSnapshot($ticket, $user);

        if (($snapshot['tracked'] ?? false) === true) {
            return (bool) ($snapshot['active'] ?? false);
        }

        return SupportParticipant::query()
            ->where('ticket_id', $ticket->getKey())
            ->where('user_id', $user->getKey())
            ->where('last_seen_at', '>=', now()->subSeconds(max(1, $ttlSeconds)))
            ->exists();
    }

    private function markTicketNotificationsRead(User $user, SupportTicket $ticket): void
    {
        NotificationRecipient::query()
            ->where('user_id', $user->getKey())
            ->whereNull('read_at')
            ->where('is_delete', false)
            ->where(function (Builder $query) use ($ticket): void {
                $query->where('ticket_id', $ticket->getKey())
                    ->orWhereHas('notification', function (Builder $notificationQuery) use ($ticket): void {
                        $notificationQuery->whereIn('link', $this->ticketLinks($ticket));
                    });
            })
            ->update([
                'read_at' => now(),
                'group_key' => null,
                'unread_count' => 0,
                'updated_at' => now(),
            ]);
    }

    public function markNotificationsRead(User $user, SupportTicket $ticket): void
    {
        $this->markTicketNotificationsRead($user, $ticket);
    }

    public function findMessageForBroadcast(int $messageId, bool $includeDeleted = false): SupportMessage
    {
        return SupportMessage::query()
            ->with(['sender.profile.avatar', 'attachments.media', 'replyTo.sender.profile.avatar', 'ticket.assignedAdmin', 'ticket.closedBy'])
            ->findOrFail($messageId);
    }

    public function presentTicket(SupportTicket $ticket): array
    {
        $ticket->loadMissing(['assignedAdmin.profile.avatar', 'closedBy']);

        return [
            'publicId' => (string) $ticket->public_id,
            'number' => (string) ($ticket->number ?: $ticket->public_id),
            'subject' => (string) $ticket->subject,
            'category' => (string) $ticket->category,
            'categoryLabel' => __('support.categories.'.$ticket->category),
            'status' => (string) $ticket->status,
            'statusLabel' => __('support.statuses.'.$ticket->status),
            'canReply' => $ticket->canReceiveReplies(),
            'isClosed' => $ticket->isClosed(),
            'lastMessageAt' => $ticket->last_message_at?->toIso8601String(),
            'lastMessageAtHuman' => $this->humanDate($ticket->last_message_at),
            'closedAtHuman' => $this->humanDate($ticket->closed_at),
            'assignedAdmin' => $this->presentAssignedAdmin($ticket, $ticket->assignedAdmin),
            'aiFeedbackAvailable' => $this->aiSupport()->feedbackAvailable($ticket),
        ];
    }

    public function presentMessage(SupportMessage $message, int $viewerId): array
    {
        $message->loadMissing(['sender.profile.avatar', 'attachments.media', 'replyTo.sender.profile.avatar', 'ticket']);
        $viewer = $this->viewerById($viewerId);
        $isDeleted = $message->deleted_at !== null;
        $canEdit = $viewer ? $this->canEditMessage($viewer, $message) : false;
        $canDelete = $viewer ? $this->canDeleteMessage($viewer, $message) : false;
        $body = $isDeleted ? __('support.message_deleted') : (string) $message->message;

        return [
            'id' => (int) $message->getKey(),
            'senderRef' => $this->participantRef($message->ticket, $message->sender_id),
            'senderRole' => (string) $message->sender_role,
            'senderName' => $this->senderName($message),
            'isAssistant' => $message->isFromAssistant(),
            'isOwn' => (int) $message->sender_id === $viewerId,
            'message' => $body,
            'rawMessage' => $canEdit ? $body : '',
            'replyTo' => $this->presentReplyTo($message),
            'isDeleted' => $isDeleted,
            'canEdit' => $canEdit,
            'canDelete' => $canDelete,
            'createdAt' => $message->created_at?->toIso8601String(),
            'createdAtHuman' => $this->humanDate($message->created_at),
            'createdAtFull' => $message->created_at?->timezone(config('app.timezone'))->format('d.m.Y H:i'),
            'editedAt' => $message->edited_at?->toIso8601String(),
            'editedAtHuman' => $this->humanDate($message->edited_at),
            'editedAtFull' => $message->edited_at?->timezone(config('app.timezone'))->format('d.m.Y H:i'),
            'createdAtTime' => $message->created_at?->timezone(config('app.timezone'))->format('H:i'),
            'createdDateKey' => $message->created_at?->timezone(config('app.timezone'))->format('Y-m-d'),
            'createdDateLabel' => $this->dateSeparatorLabel($message->created_at),
            'senderUsername' => null,
            'senderIsVerified' => (bool) ($message->sender?->is_verified ?? false),
            'senderAvatarUrl' => UserProfileData::avatarUrl($message->sender),
            'attachments' => $isDeleted ? [] : $message->attachments
                ->map(fn (SupportAttachment $attachment): array => $this->presentAttachment($attachment))
                ->values()
                ->all(),
        ];
    }

    /**
     * Opaque, per-ticket stand-in for a participant, so a customer never learns a
     * staff row id and the same person cannot be correlated across tickets.
     */
    public function participantRef(?SupportTicket $ticket, mixed $userId): ?string
    {
        $userId = (int) $userId;

        if (! $ticket instanceof SupportTicket || $userId < 1) {
            return null;
        }

        return substr(
            hash_hmac('sha256', 'support-participant|'.$ticket->getKey().'|'.$userId, (string) config('app.key')),
            0,
            16,
        );
    }

    public function presentAttachment(SupportAttachment $attachment): array
    {
        $attachment->loadMissing(['media', 'message.ticket']);
        $media = $attachment->media;
        $ticket = $attachment->message?->ticket;
        $mimeType = (string) ($media?->mime_type ?: 'application/octet-stream');
        $locale = Localization::normalize($ticket?->locale)
            ?? Localization::normalize(app()->getLocale())
            ?? Localization::defaultLocale();
        $temporaryUrl = ($ticket instanceof SupportTicket && $attachment->uuid !== '')
            ? URL::temporarySignedRoute('support.attachments.show', now()->addMinutes((int) config('support.attachments.temporary_url_minutes', 30)), [
                'locale' => $locale,
                'ticket' => $ticket->public_id,
                'attachment' => $attachment->uuid,
            ], absolute: false)
            : '#';
        $previewUrl = (str_starts_with($mimeType, 'image/') || strcasecmp($mimeType, 'application/pdf') === 0)
            ? $temporaryUrl
            : null;

        return [
            'uuid' => (string) $attachment->uuid,
            'name' => (string) ($media?->original_name ?: __('support.attachment')),
            'mimeType' => $mimeType,
            'size' => (int) ($media?->size_bytes ?: 0),
            'sizeLabel' => $this->fileSize((int) ($media?->size_bytes ?: 0)),
            'url' => $temporaryUrl,
            'previewUrl' => $previewUrl,
        ];
    }

    public function humanDate(?CarbonInterface $date): ?string
    {
        if (! $date) {
            return null;
        }

        $now = now()->timezone(config('app.timezone'));
        $dateTimestamp = $date->getTimestamp();
        $nowTimestamp = $now->getTimestamp();
        $diff = abs($nowTimestamp - $dateTimestamp);
        $isFuture = $dateTimestamp > $nowTimestamp;

        if ($diff >= 31_536_000) {
            $unit = 'year';
            $count = max(1, intdiv($diff, 31_536_000));
        } elseif ($diff >= 2_592_000) {
            $unit = 'month';
            $count = max(1, intdiv($diff, 2_592_000));
        } elseif ($diff >= 86_400) {
            $unit = 'day';
            $count = max(1, intdiv($diff, 86_400));
        } elseif ($diff >= 3_600) {
            $unit = 'hour';
            $count = max(1, intdiv($diff, 3_600));
        } elseif ($diff >= 60) {
            $unit = 'minute';
            $count = max(1, intdiv($diff, 60));
        } else {
            $unit = 'second';
            $count = max(1, $diff);
        }

        return trim(trans_choice('notifications.relative.'.$unit, $count, ['count' => $count]).' '.__('notifications.relative.'.($isFuture ? 'from_now' : 'ago')));
    }

    public function presentParticipant(SupportParticipant $participant, bool $includePresence = true): array
    {
        $participant->loadMissing(['ticket', 'user.profile.avatar']);
        $ttlSeconds = $this->activePresenceTtlSeconds();
        $typingTtlSeconds = max(1, (int) config('support.presence.typing_ttl_seconds', 6));
        $snapshot = $includePresence && $participant->ticket && $participant->user
            ? $this->presenceSnapshot($participant->ticket, $participant->user, $participant)
            : null;
        $snapshotTracked = is_array($snapshot) && (($snapshot['tracked'] ?? false) === true);
        $lastSeenAt = $includePresence
            ? (($snapshot['last_seen_at'] ?? null) instanceof CarbonInterface ? $snapshot['last_seen_at'] : $participant->last_seen_at)
            : null;
        $lastTypingAt = $includePresence
            ? (($snapshot['last_typing_at'] ?? null) instanceof CarbonInterface ? $snapshot['last_typing_at'] : $participant->last_typing_at)
            : null;
        $online = $includePresence
            ? ($snapshotTracked
                ? (bool) ($snapshot['active'] ?? false)
                : ($lastSeenAt !== null && $lastSeenAt->gte(now()->subSeconds($ttlSeconds))))
            : false;
        $typing = $includePresence
            ? ($snapshotTracked
                ? (bool) ($snapshot['typing'] ?? false)
                : ($lastTypingAt !== null && $lastTypingAt->gte(now()->subSeconds($typingTtlSeconds))))
            : false;
        $lastReadMessageId = $includePresence
            ? max(
                0,
                (int) ($snapshot['last_read_message_id'] ?? 0),
                (int) ($participant->last_read_message_id ?: 0),
            )
            : 0;

        return [
            'ref' => $this->participantRef($participant->ticket, $participant->user_id),
            'role' => (string) $participant->role,
            'name' => (string) ($participant->user?->name ?: __('support.unknown_sender')),
            'username' => null,
            'isVerified' => (bool) ($participant->user?->is_verified ?: false),
            'avatarUrl' => UserProfileData::avatarUrl($participant->user),
            'presenceVisible' => $includePresence,
            'lastReadMessageId' => $lastReadMessageId,
            'online' => $online,
            'typing' => $typing,
            'onlineUntil' => $online ? now()->addSeconds($ttlSeconds)->toIso8601String() : null,
            'typingUntil' => $lastTypingAt?->copy()->addSeconds($typingTtlSeconds)->toIso8601String(),
            'lastSeenAt' => $lastSeenAt?->toIso8601String(),
            'lastSeenAtHuman' => $this->humanDate($lastSeenAt),
            'lastSeenAtFull' => $lastSeenAt?->timezone(config('app.timezone'))->format('d.m.Y H:i'),
        ];
    }

    public function presentCounterpart(SupportTicket $ticket, User $viewer): ?array
    {
        $ticket->loadMissing(['participants.user.profile.avatar', 'assignedAdmin.profile.avatar']);
        $viewerIsOwner = (int) $ticket->user_id === (int) $viewer->getKey();

        if ($viewerIsOwner && $ticket->assignedAdmin) {
            return $this->presentAssignedAdmin($ticket, $ticket->assignedAdmin);
        }

        $participant = $ticket->participants
            ->filter(fn (SupportParticipant $participant): bool => (int) $participant->user_id !== (int) $viewer->getKey())
            ->when(
                $viewerIsOwner,
                fn (Collection $participants): Collection => $participants
                    ->sortByDesc(fn (SupportParticipant $participant): int => in_array($participant->role, [SupportMessage::ROLE_ADMIN, SupportMessage::ROLE_OPERATOR], true) ? 1 : 0),
                fn (Collection $participants): Collection => $participants
                    ->sortByDesc(fn (SupportParticipant $participant): int => $participant->role === SupportMessage::ROLE_USER ? 1 : 0),
            )
            ->first();

        if (! $participant) {
            return null;
        }

        $includePresence = ! $viewerIsOwner && $participant->role === SupportMessage::ROLE_USER;
        $payload = $this->presentParticipant($participant, $includePresence);
        $siteLastActiveAt = $includePresence && $payload['lastSeenAt'] === null && $participant->user
            ? $this->siteLastActiveAt($participant->user)
            : null;

        return [
            ...$payload,
            'siteLastActiveAtFull' => $siteLastActiveAt?->timezone(config('app.timezone'))->format('d.m.Y H:i'),
        ];
    }

    private function siteLastActiveAt(User $user): ?CarbonInterface
    {
        $sessionActivity = config('session.driver') === 'database'
            ? (int) (DB::connection(config('session.connection'))
                ->table((string) config('session.table', 'sessions'))
                ->where('user_id', $user->getKey())
                ->max('last_activity') ?? 0)
            : 0;
        $sessionAt = $sessionActivity > 0 ? Carbon::createFromTimestamp($sessionActivity) : null;
        $loginAt = $user->last_login_at;

        if ($sessionAt && $loginAt) {
            return $sessionAt->gt($loginAt) ? $sessionAt : $loginAt;
        }

        return $sessionAt ?? $loginAt;
    }

    private function presentAssignedAdmin(SupportTicket $ticket, ?User $admin): ?array
    {
        if (! $admin) {
            return null;
        }

        $admin->loadMissing('profile.avatar');

        return [
            'ref' => $this->participantRef($ticket, $admin->getKey()),
            'role' => $this->staffRole($admin),
            'name' => (string) ($admin->name ?: __('support.unknown_sender')),
            'username' => null,
            'isVerified' => (bool) ($admin->is_verified ?? false),
            'avatarUrl' => UserProfileData::avatarUrl($admin),
            'presenceVisible' => false,
            'lastReadMessageId' => 0,
            'online' => false,
            'typing' => false,
            'onlineUntil' => null,
            'typingUntil' => null,
            'lastSeenAt' => null,
            'lastSeenAtHuman' => null,
            'lastSeenAtFull' => null,
        ];
    }

    private function dateSeparatorLabel(?CarbonInterface $date): ?string
    {
        if (! $date) {
            return null;
        }

        $localDate = $date->timezone(config('app.timezone'))->startOfDay();
        $today = now()->timezone(config('app.timezone'))->startOfDay();

        if ($localDate->equalTo($today)) {
            return __('support.date_today');
        }

        if ($localDate->equalTo($today->copy()->subDay())) {
            return __('support.date_yesterday');
        }

        return $localDate->format('d.m.Y');
    }

    private function presentReplyTo(SupportMessage $message): ?array
    {
        $reply = $message->replyTo;

        if (! $reply) {
            return null;
        }

        $isDeleted = $reply->deleted_at !== null;

        return [
            'id' => (int) $reply->getKey(),
            'senderRef' => $this->participantRef($message->ticket, $reply->sender_id),
            'message' => $isDeleted ? __('support.message_deleted') : Str::limit((string) $reply->message, 140),
            'isDeleted' => $isDeleted,
        ];
    }

    private function canViewAssignedTickets(User $user): bool
    {
        return $user->hasAdminPermission(config('admin.permissions.support_reply'));
    }

    public function staffUsers(): Collection
    {
        if (! AdminSupport::isReady()) {
            return collect();
        }

        try {
            $ids = $this->staffUserIds(includeViewOnly: true);

            if ($ids === []) {
                return collect();
            }

            return User::query()
                ->whereIn('id', $ids)
                ->get()
                ->sortBy(function (User $user) use ($ids): int {
                    $position = array_search((int) $user->getKey(), $ids, true);

                    return $position === false ? PHP_INT_MAX : $position;
                })
                ->values();
        } catch (Throwable) {
            return collect();
        }
    }

    public function assignableUsers(): Collection
    {
        if (! AdminSupport::isReady()) {
            return collect();
        }

        try {
            $ids = $this->staffUserIds(includeViewOnly: false);

            if ($ids === []) {
                return collect();
            }

            return User::query()
                ->whereIn('id', $ids)
                ->get()
                ->sortBy(function (User $user) use ($ids): int {
                    $position = array_search((int) $user->getKey(), $ids, true);

                    return $position === false ? PHP_INT_MAX : $position;
                })
                ->values();
        } catch (Throwable) {
            return collect();
        }
    }

    private function messageForTicket(SupportTicket $ticket, SupportMessage $message): SupportMessage
    {
        return SupportMessage::query()
            ->with(['ticket'])
            ->where('ticket_id', $ticket->getKey())
            ->where('type', SupportMessage::TYPE_MESSAGE)
            ->findOrFail($message->getKey());
    }

    private function normalizeReplyToId(SupportTicket $ticket, mixed $replyToId): ?int
    {
        $replyToId = (int) $replyToId;

        if ($replyToId < 1) {
            return null;
        }

        return SupportMessage::query()
            ->where('ticket_id', $ticket->getKey())
            ->where('type', SupportMessage::TYPE_MESSAGE)
            ->whereKey($replyToId)
            ->exists()
                ? $replyToId
                : null;
    }

    private function viewerById(int $viewerId): ?User
    {
        if ($viewerId < 1) {
            return null;
        }

        if (array_key_exists($viewerId, $this->viewerCache)) {
            return $this->viewerCache[$viewerId];
        }

        return $this->viewerCache[$viewerId] = User::query()->find($viewerId);
    }

    private function canEditMessage(User $actor, SupportMessage $message): bool
    {
        if ($message->deleted_at !== null || $message->type !== SupportMessage::TYPE_MESSAGE) {
            return false;
        }

        // An edit carries the body alone, so an attachment-only message has nothing
        // to change and StoreSupportReplyRequest would refuse the empty body it would post.
        if (trim((string) $message->message) === '') {
            return false;
        }

        $message->loadMissing('ticket');
        $ticket = $message->ticket;
        $ownsMessage = (int) $message->sender_id === (int) $actor->getKey();

        if (! $ownsMessage) {
            return false;
        }

        if ($this->canReplyAsStaff($actor)) {
            return true;
        }

        return ! $ticket->isClosed()
            && (int) $ticket->user_id === (int) $actor->getKey()
            && $message->sender_role === SupportMessage::ROLE_USER;
    }

    private function canDeleteMessage(User $actor, SupportMessage $message): bool
    {
        if ($message->deleted_at !== null || $message->type !== SupportMessage::TYPE_MESSAGE) {
            return false;
        }

        $message->loadMissing('ticket');
        $ticket = $message->ticket;

        return $actor->can('deleteMessage', [$ticket, $message]);
    }

    /**
     * @template TSaved
     *
     * @param  list<MediaAsset>  $media
     * @param  Closure(): TSaved  $save
     * @return TSaved
     */
    private function saveWithMedia(array $media, Closure $save): mixed
    {
        try {
            return DB::transaction($save);
        } catch (Throwable $e) {
            $this->discardMedia($media);

            throw $e;
        }
    }

    /**
     * @param  list<MediaAsset>  $media
     */
    private function attachMedia(SupportMessage $message, array $media): void
    {
        foreach ($media as $asset) {
            SupportAttachment::query()->create([
                'message_id' => $message->getKey(),
                'media_id' => $asset->getKey(),
            ]);
        }
    }

    /**
     * @param  list<MediaAsset>  $media
     */
    private function discardMedia(array $media): void
    {
        foreach ($media as $asset) {
            try {
                MediaAssetReferences::purge(
                    $asset,
                    fn (MediaAsset $row) => $this->mediaUploads->deleteAssetFile($row),
                    withOtherColumns: true,
                );
            } catch (Throwable $e) {
                report($e);
            }
        }
    }

    private function attachmentFailure(Throwable $e): Throwable
    {
        if ($e instanceof CdnMediaRefused) {
            return ValidationException::withMessages(['attachments' => $e->userMessage()]);
        }

        if (! $e instanceof RuntimeException) {
            return $e;
        }

        if ($e->getMessage() === 'image_dimensions_too_large') {
            return ValidationException::withMessages(['attachments' => __('support.errors.attachment_too_large')]);
        }

        report($e);

        return ValidationException::withMessages(['attachments' => __('support.errors.attachment_failed')]);
    }

    /**
     * @return list<MediaAsset>
     */
    private function storeAttachments(string $ticketPublicId, mixed $attachments, User $user): array
    {
        if (! $this->hasAttachments($attachments)) {
            return [];
        }

        $this->validateSupportAttachments($attachments);

        $executionLimit = (int) ini_get('max_execution_time');
        $usesCdn = $this->mediaUploads->usesCdn();
        $directory = 'support/'.$ticketPublicId;
        $stored = [];

        foreach ($attachments as $file) {
            if (! $file instanceof UploadedFile || ! $file->isValid()) {
                continue;
            }

            // Every attachment is its own upload round trip, so the request budget is
            // spent per file; without this reset a multi-file reply dies mid-upload and
            // the whole message is lost.
            if ($executionLimit > 0) {
                @set_time_limit($executionLimit);
            }

            $mimeType = strtolower(trim((string) ($file->getMimeType() ?: $file->getClientMimeType() ?: '')));

            try {
                // The CDN scans what it stores and assertStoredAssetIsClean() refuses every
                // verdict but a clean one, so a second scan of the same bytes here buys
                // nothing. A local-disk store has no scanner behind it and keeps this one.
                if (! $usesCdn) {
                    $this->malwareScanner->assertClean($file);
                }

                $stored[] = $media = str_starts_with($mimeType, 'image/')
                    ? $this->imageUploads->storeUploadedImage(
                        refuseUnusable: true,
                        user: $user,
                        file: $file,
                        kind: 'support-attachment',
                        visibility: 'private',
                        localStore: function (array $image) use ($directory, $user): MediaAsset {
                            $path = sprintf('%s/%s.%s', $directory, (string) Str::ulid(), $image['extension']);

                            if (! Storage::disk('local')->put($path, $image['binary'])) {
                                throw new \RuntimeException('support_attachment_store_failed');
                            }

                            return MediaAsset::query()->create([
                                'user_id' => $user->getKey(),
                                'disk' => 'local',
                                'path' => $path,
                                'original_name' => $image['original_name'],
                                'mime_type' => $image['mime_type'],
                                'size_bytes' => $image['size_bytes'],
                                'kind' => 'support-attachment',
                                'metadata' => $image['metadata'],
                            ]);
                        },
                    )
                    : $this->mediaUploads->storeUploadedFile(
                        refuseUnusable: true,
                        user: $user,
                        file: $file,
                        kind: 'support-attachment',
                        visibility: 'private',
                        localStore: function () use ($directory, $file, $user): MediaAsset {
                            $extension = $file->extension() ?: $file->guessExtension() ?: 'bin';
                            $filename = (string) Str::ulid().'.'.Str::lower($extension);
                            $path = $file->storeAs($directory, $filename, 'local');

                            if (! is_string($path) || $path === '') {
                                throw new \RuntimeException('support_attachment_store_failed');
                            }

                            return MediaAsset::query()->create([
                                'user_id' => $user->getKey(),
                                'disk' => 'local',
                                'path' => $path,
                                'original_name' => Str::limit($file->getClientOriginalName(), 180, ''),
                                'mime_type' => $file->getMimeType() ?: $file->getClientMimeType() ?: 'application/octet-stream',
                                'size_bytes' => $file->getSize() ?: 0,
                                'kind' => 'support-attachment',
                            ]);
                        },
                    );

                $this->malwareScanner->assertStoredAssetIsClean($media);
            } catch (Throwable $e) {
                $this->discardMedia($stored);

                throw $this->attachmentFailure($e);
            }
        }

        return $stored;
    }

    private function validateSupportAttachments(mixed $attachments): void
    {
        $files = collect($attachments instanceof EloquentCollection || $attachments instanceof Collection ? $attachments->all() : $attachments)
            ->filter(fn (mixed $file): bool => $file instanceof UploadedFile && $file->isValid())
            ->values()
            ->all();

        if ($files === []) {
            return;
        }

        $maxFiles = max(1, (int) config('support.attachments.max_files', 5));
        $maxSizeKb = max(1, (int) config('support.attachments.max_size_kb', UploadPolicy::DEFAULT_IMAGE_MAX_KB));
        $extensions = implode(',', (array) config('support.attachments.extensions', []));
        $mimetypes = implode(',', (array) config('support.attachments.mimetypes', []));

        Validator::make(
            ['attachments' => $files],
            [
                'attachments' => ['required', 'array', 'max:'.$maxFiles],
                'attachments.*' => [
                    'file',
                    'max:'.$maxSizeKb,
                    'extensions:'.$extensions,
                    'mimes:'.$extensions,
                    'mimetypes:'.$mimetypes,
                ],
            ],
            [],
            [
                'attachments' => __('support.fields.attachments'),
                'attachments.*' => __('support.fields.attachment'),
            ],
        )->validate();
    }

    private function recordStatusEvent(SupportTicket $ticket, ?string $fromStatus, string $toStatus, ?User $actor): void
    {
        SupportTicketEvent::query()->create([
            'ticket_id' => $ticket->getKey(),
            'actor_id' => $actor?->getKey(),
            'kind' => SupportTicketEvent::KIND_STATUS,
            'from_status' => $fromStatus,
            'to_status' => $toStatus,
            'created_at' => now(),
        ]);
    }

    /**
     * The one "a person is needed" notification of an AI-tracked ticket: the session row
     * lock makes the creation path, a handoff and a sweeper race collapse into one call.
     */
    public function notifyStaffOnce(SupportTicket $ticket, ?SupportMessage $message, User $sender): bool
    {
        $session = AiSupportSession::query()
            ->where('ticket_id', $ticket->getKey())
            ->lockForUpdate()
            ->first();

        if ($session instanceof AiSupportSession) {
            if ($session->staff_notified_at !== null) {
                return false;
            }

            $session->forceFill(['staff_notified_at' => now()])->save();
        }

        $this->notifyStaff($ticket, $message, $sender, grouped: true);

        return true;
    }

    public function notifyOwnerOfAssistantReply(SupportTicket $ticket, SupportMessage $message): void
    {
        $ticket->loadMissing('user');

        $this->notifyUsers(
            collect([$ticket->user]),
            $ticket,
            NotificationSender::assistant(),
            'success',
            grouped: true,
            message: $message,
        );
    }

    /**
     * Writes an assistant message on a ticket the caller has locked. A visible answer
     * leaves the ticket waiting on the user and notifies the owner; a shadow draft is
     * an internal note nobody is notified about.
     */
    public function appendAssistantMessage(SupportTicket $ticket, string $body, string $type = SupportMessage::TYPE_MESSAGE): SupportMessage
    {
        $message = SupportMessage::query()->create([
            'ticket_id' => $ticket->getKey(),
            'sender_id' => null,
            'sender_role' => SupportMessage::ROLE_ASSISTANT,
            'type' => $type,
            'message' => $body,
        ]);

        if ($type === SupportMessage::TYPE_MESSAGE) {
            $this->moveStatusForAi($ticket, SupportTicket::STATUS_WAITING_USER);
            $ticket->forceFill(['last_message_at' => now()])->save();
            $this->notifyOwnerOfAssistantReply($ticket, $message);
            event(new SupportMessageCreated((int) $message->getKey()));
        }

        return $message;
    }

    public function appendSystemNotice(SupportTicket $ticket, string $body): SupportMessage
    {
        $message = SupportMessage::query()->create([
            'ticket_id' => $ticket->getKey(),
            'sender_id' => null,
            'sender_role' => SupportMessage::ROLE_SYSTEM,
            'type' => SupportMessage::TYPE_MESSAGE,
            'message' => $body,
        ]);

        event(new SupportMessageCreated((int) $message->getKey()));

        return $message;
    }

    public function appendHandoffNotice(SupportTicket $ticket, string $body): SupportMessage
    {
        $message = SupportMessage::query()->create([
            'ticket_id' => $ticket->getKey(),
            'sender_id' => null,
            'sender_role' => SupportMessage::ROLE_SYSTEM,
            'type' => SupportMessage::TYPE_MESSAGE,
            'message' => $body,
        ]);

        $this->moveStatusForAi($ticket, SupportTicket::STATUS_IN_REVIEW);
        $ticket->forceFill(['last_message_at' => now()])->save();
        event(new SupportMessageCreated((int) $message->getKey()));

        return $message;
    }

    public function moveStatusForAi(SupportTicket $ticket, string $status): void
    {
        $fromStatus = $ticket->status;

        if ($fromStatus === $status || $ticket->isClosed()) {
            return;
        }

        $ticket->forceFill([
            'status' => $status,
            'resolved_at' => $status === SupportTicket::STATUS_RESOLVED ? now() : null,
        ])->save();

        $this->recordStatusEvent($ticket, $fromStatus, $status, null);
        event(new SupportTicketUpdated((int) $ticket->getKey()));
    }

    private function aiSupport(): AiSupportOrchestrator
    {
        return app(AiSupportOrchestrator::class);
    }

    private function notifyStaff(SupportTicket $ticket, ?SupportMessage $message, User $sender, bool $grouped = false): void
    {
        if ($ticket->assigned_admin_id) {
            $assignedAdmin = User::query()->find($ticket->assigned_admin_id);

            if (! $assignedAdmin
                || (int) $assignedAdmin->getKey() === (int) $sender->getKey()
                || ! $this->canReplyAsStaff($assignedAdmin)) {
                return;
            }

            $this->notifyUsers(
                collect([$assignedAdmin]),
                $ticket,
                NotificationSender::user($sender),
                'info',
                grouped: $grouped,
                message: $message,
            );

            return;
        }

        $recipients = EloquentCollection::make($this->assignableUsers()->all())
            ->loadMissing(['roles', 'permissions'])
            ->reject(fn (User $staff): bool => (int) $staff->getKey() === (int) $sender->getKey())
            ->reject(fn (User $staff): bool => $this->isSuperadmin($staff))
            ->filter(fn (User $staff): bool => $this->canReplyAsStaff($staff));

        $this->notifyUsers(
            $recipients,
            $ticket,
            NotificationSender::user($sender),
            'info',
            grouped: $grouped,
            message: $message,
        );
    }

    private function notifyTicketOwner(SupportTicket $ticket, ?SupportMessage $message, User $sender, bool $grouped = false): void
    {
        $ticket->loadMissing('user');
        $owner = $ticket->user;

        if ((int) $owner->getKey() === (int) $sender->getKey()) {
            return;
        }

        $this->notifyUsers(
            collect([$owner]),
            $ticket,
            NotificationSender::user($sender),
            'success',
            grouped: $grouped,
            message: $message,
        );
    }

    private function notifyAssignedAdmin(SupportTicket $ticket, User $actor, ?User $admin): void
    {
        if (! $admin) {
            return;
        }

        if ($this->isActiveInTicket($admin, $ticket)) {
            return;
        }

        $now = now();
        $groupKey = $this->ticketAssignmentNotificationGroupKey($ticket);
        $recipient = $this->existingTicketNotificationRecipient($admin, $ticket, $groupKey);

        if ($recipient?->notification) {
            $recipient->notification->forceFill(
                $this->ticketAssignmentNotificationPayload($admin, $ticket, $actor)
            )->save();

            $recipient->forceFill([
                'group_key' => $groupKey,
                'ticket_id' => $ticket->getKey(),
                'last_message_id' => null,
                'read_at' => null,
                'is_delete' => false,
                'unread_count' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ])->save();

            event(new UserNotificationsUpdated(
                (int) $admin->getKey(),
                UserNotificationsUpdated::ACTION_CREATED,
                (int) $recipient->getKey(),
            ));

            return;
        }

        $notification = Notification::query()->create(
            $this->ticketAssignmentNotificationPayload($admin, $ticket, $actor)
        );

        NotificationRecipient::query()->create([
            'notification_id' => $notification->getKey(),
            'user_id' => $admin->getKey(),
            'group_key' => $groupKey,
            'ticket_id' => $ticket->getKey(),
            'last_message_id' => null,
            'unread_count' => 1,
            'created_at' => $now,
            'updated_at' => $now,
        ]);
    }

    private function notifyCloseCounterpart(SupportTicket $ticket, User $actor): void
    {
        $staffActor = $this->canReplyAsStaff($actor) && (int) $ticket->user_id !== (int) $actor->getKey();

        if ($staffActor) {
            $this->notifyTicketOwner($ticket, null, $actor);

            return;
        }

        $this->notifyStaff($ticket, null, $actor);
    }

    private function notifyUsers(
        Collection $users,
        SupportTicket $ticket,
        NotificationSender $sender,
        string $type,
        bool $grouped = false,
        ?SupportMessage $message = null,
    ): void {
        $users = $users
            ->filter(fn ($user): bool => $user instanceof User)
            ->unique(fn (User $user): int => (int) $user->getKey())
            ->reject(fn (User $user): bool => $this->isActiveInTicket($user, $ticket))
            ->values();

        if ($users->isEmpty()) {
            return;
        }

        $users->each(function (User $user) use ($ticket, $sender, $type, $grouped, $message): void {
            $now = now();

            if ($grouped) {
                $groupKey = $this->ticketNotificationGroupKey($ticket);
                $recipient = $this->existingTicketNotificationRecipient($user, $ticket, $groupKey);
                $unreadCount = max(1, (int) ($recipient?->unread_count ?? 0));

                if ($recipient?->notification) {
                    $unreadCount++;
                    $recipient->notification->forceFill(
                        $this->ticketThreadNotificationPayload($user, $ticket, $sender, $type, $unreadCount)
                    )->save();
                    $recipient->forceFill([
                        'group_key' => $groupKey,
                        'ticket_id' => $ticket->getKey(),
                        'last_message_id' => $message?->getKey(),
                        'unread_count' => $unreadCount,
                        'created_at' => $now,
                        'updated_at' => $now,
                    ])->save();

                    event(new UserNotificationsUpdated(
                        (int) $user->getKey(),
                        UserNotificationsUpdated::ACTION_CREATED,
                        (int) $recipient->getKey(),
                    ));

                    return;
                }

                $notification = Notification::query()->create(
                    $this->ticketThreadNotificationPayload($user, $ticket, $sender, $type, 1)
                );

                NotificationRecipient::query()->create([
                    'notification_id' => $notification->getKey(),
                    'user_id' => $user->getKey(),
                    'group_key' => $groupKey,
                    'ticket_id' => $ticket->getKey(),
                    'last_message_id' => $message?->getKey(),
                    'unread_count' => 1,
                    'created_at' => $now,
                    'updated_at' => $now,
                ]);

                return;
            }

            $notification = Notification::query()->create(
                $this->ticketNotificationPayload($user, $ticket, $sender, $type)
            );

            NotificationRecipient::query()->create([
                'notification_id' => $notification->getKey(),
                'user_id' => $user->getKey(),
                'ticket_id' => $ticket->getKey(),
                'last_message_id' => $message?->getKey(),
                'unread_count' => 1,
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        });
    }

    private function existingTicketNotificationRecipient(User $user, SupportTicket $ticket, string $groupKey): ?NotificationRecipient
    {
        $context = str_starts_with($groupKey, 'support-assignment:')
            ? 'support-assignment'
            : 'support-thread';

        // The candidate set is this user's unread rows on this one ticket — a
        // handful behind an indexed filter — so the group/context test runs in
        // PHP, as the sibling dedupe in NotificationService already does. The
        // previous OR + JSON-path subquery could scan `notifications` inside
        // the transaction that holds the ticket row lock.
        $matching = NotificationRecipient::query()
            ->with('notification')
            ->lockForUpdate()
            ->where('user_id', $user->getKey())
            ->where('ticket_id', $ticket->getKey())
            ->whereNull('read_at')
            ->where('is_delete', false)
            ->orderByDesc('id')
            ->get()
            ->filter(function (NotificationRecipient $recipient) use ($groupKey, $context): bool {
                if ((string) $recipient->group_key === $groupKey) {
                    return true;
                }

                $params = $recipient->notification?->params;

                return is_array($params) && (string) ($params['context'] ?? '') === $context;
            })
            ->values();

        if ($matching->isEmpty()) {
            return null;
        }

        $primary = $matching->first();
        $duplicates = $matching->slice(1);

        if ($duplicates->isNotEmpty()) {
            $duplicates
                ->filter(fn (NotificationRecipient $recipient): bool => $recipient->notification !== null)
                ->each(function (NotificationRecipient $recipient) use ($user): void {
                    $recipient->forceFill([
                        'is_delete' => true,
                        'group_key' => null,
                        'unread_count' => 0,
                        'updated_at' => now(),
                    ])->save();

                    $uuid = (string) ($recipient->notification->uuid ?? '');

                    if ($uuid !== '') {
                        event(new UserNotificationsUpdated(
                            (int) $user->getKey(),
                            UserNotificationsUpdated::ACTION_DELETED,
                            null,
                            [$uuid],
                        ));
                    }
                });
        }

        return $primary;
    }

    private function latestTicketMessage(SupportTicket $ticket): ?SupportMessage
    {
        $message = $ticket->messages()->latest('id')->first();

        return $message instanceof SupportMessage ? $message : null;
    }

    private function normalizePresenceClientId(?string $clientId): ?string
    {
        $normalized = trim((string) $clientId);

        if ($normalized === '' || strlen($normalized) > 120) {
            return null;
        }

        return preg_match('/^[A-Za-z0-9:_-]+$/', $normalized) === 1
            ? $normalized
            : null;
    }

    private function syncPresenceSnapshot(
        User $user,
        SupportTicket $ticket,
        string $clientId,
        ?SupportParticipant $participant,
        ?SupportMessage $message,
        string $role,
        ?bool $typing,
        bool $active,
        bool $read,
        CarbonInterface $occurredAt,
    ): array {
        $ttlSeconds = $this->activePresenceTtlSeconds();
        $indexTtlSeconds = $ttlSeconds + 120;
        $indexKey = $this->presenceIndexCacheKey($ticket, $user);
        $stateKey = $this->presenceStateCacheKey($ticket, $user, $clientId);
        $clientIds = Cache::get($indexKey);
        $clientIds = is_array($clientIds) ? array_values(array_unique(array_filter($clientIds, 'is_string'))) : [];
        $previousState = Cache::get($stateKey);
        $previousState = is_array($previousState) ? $previousState : [];

        if ($active) {
            if (! in_array($clientId, $clientIds, true)) {
                $clientIds[] = $clientId;
            }

            Cache::put($stateKey, [
                'role' => $role,
                'last_seen_at' => $occurredAt->toIso8601String(),
                'last_typing_at' => $typing === true
                    ? $occurredAt->toIso8601String()
                    : ($typing === false ? null : ($previousState['last_typing_at'] ?? null)),
                'last_read_message_id' => $read ? (int) ($message?->getKey() ?? 0) : (int) ($previousState['last_read_message_id'] ?? 0),
                'last_read_at' => $read
                    ? $occurredAt->toIso8601String()
                    : ($previousState['last_read_at'] ?? null),
            ], now()->addSeconds($indexTtlSeconds));
        } else {
            Cache::forget($stateKey);
            $clientIds = array_values(array_filter($clientIds, fn (string $knownClientId): bool => $knownClientId !== $clientId));
        }

        Cache::put($indexKey, $clientIds, now()->addSeconds($indexTtlSeconds));

        $snapshot = $this->presenceSnapshot($ticket, $user, $participant);

        if (($snapshot['active'] ?? false) === false && $active === false) {
            $snapshot['last_seen_at'] = $occurredAt;
        }

        if ($read) {
            $snapshot['last_read_message_id'] = max(
                (int) ($snapshot['last_read_message_id'] ?? 0),
                (int) ($message?->getKey() ?? 0),
            );
            $snapshot['last_read_at'] = $occurredAt;
        }

        return $snapshot;
    }

    private function presenceSnapshot(
        SupportTicket $ticket,
        User $user,
        ?SupportParticipant $participant = null,
    ): array {
        $ttlSeconds = $this->activePresenceTtlSeconds();
        $typingTtlSeconds = max(1, (int) config('support.presence.typing_ttl_seconds', 6));
        $indexKey = $this->presenceIndexCacheKey($ticket, $user);
        $cachedClientIds = Cache::get($indexKey);
        $tracked = is_array($cachedClientIds);
        $clientIds = $tracked ? array_values(array_unique(array_filter($cachedClientIds, 'is_string'))) : [];
        $activeStates = [];
        $lastSeenAt = $participant?->last_seen_at;
        $lastTypingAt = $participant?->last_typing_at;
        $lastReadMessageId = $participant ? (int) ($participant->last_read_message_id ?: 0) : 0;
        $lastReadAt = $participant?->last_read_at;

        foreach ($clientIds as $clientId) {
            $state = Cache::get($this->presenceStateCacheKey($ticket, $user, $clientId));

            if (! is_array($state)) {
                continue;
            }

            $stateLastSeenAt = $this->parsePresenceTimestamp($state['last_seen_at'] ?? null);

            if (! $stateLastSeenAt || $stateLastSeenAt->lt(now()->subSeconds($ttlSeconds))) {
                continue;
            }

            $activeStates[] = $state;
            $lastSeenAt = $this->latestPresenceTime($lastSeenAt, $stateLastSeenAt);

            $stateLastTypingAt = $this->parsePresenceTimestamp($state['last_typing_at'] ?? null);
            if ($stateLastTypingAt && $stateLastTypingAt->gte(now()->subSeconds($typingTtlSeconds))) {
                $lastTypingAt = $this->latestPresenceTime($lastTypingAt, $stateLastTypingAt);
            }

            $lastReadMessageId = max($lastReadMessageId, (int) ($state['last_read_message_id'] ?? 0));
            $lastReadAt = $this->latestPresenceTime($lastReadAt, $this->parsePresenceTimestamp($state['last_read_at'] ?? null));
        }

        if ($tracked) {
            $normalizedActiveClientIds = [];

            foreach ($clientIds as $clientId) {
                $state = Cache::get($this->presenceStateCacheKey($ticket, $user, $clientId));

                if (! is_array($state)) {
                    continue;
                }

                $stateLastSeenAt = $this->parsePresenceTimestamp($state['last_seen_at'] ?? null);

                if (! $stateLastSeenAt || $stateLastSeenAt->lt(now()->subSeconds($ttlSeconds))) {
                    Cache::forget($this->presenceStateCacheKey($ticket, $user, $clientId));

                    continue;
                }

                $normalizedActiveClientIds[] = $clientId;
            }

            Cache::put($indexKey, array_values(array_unique($normalizedActiveClientIds)), now()->addSeconds($ttlSeconds + 120));
        }

        if ($activeStates === []) {
            $lastTypingAt = null;
        }

        return [
            'tracked' => $tracked,
            'active' => $activeStates !== [],
            'typing' => $lastTypingAt !== null && $lastTypingAt->gte(now()->subSeconds($typingTtlSeconds)),
            'last_seen_at' => $lastSeenAt,
            'last_typing_at' => $lastTypingAt,
            'last_read_message_id' => $lastReadMessageId,
            'last_read_at' => $lastReadAt,
        ];
    }

    private function presenceIndexCacheKey(SupportTicket $ticket, User $user): string
    {
        return sprintf('support:presence:ticket:%d:user:%d:index', $ticket->getKey(), $user->getKey());
    }

    private function presenceStateCacheKey(SupportTicket $ticket, User $user, string $clientId): string
    {
        return sprintf('support:presence:ticket:%d:user:%d:client:%s', $ticket->getKey(), $user->getKey(), $clientId);
    }

    private function parsePresenceTimestamp(mixed $value): ?CarbonInterface
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            return Carbon::parse($value);
        } catch (Throwable) {
            return null;
        }
    }

    private function latestPresenceTime(?CarbonInterface $first, ?CarbonInterface $second): ?CarbonInterface
    {
        if (! $first) {
            return $second;
        }

        if (! $second) {
            return $first;
        }

        return $first->gte($second) ? $first : $second;
    }

    private function activePresenceTtlSeconds(): int
    {
        return max(75, (int) config('support.presence.ttl_seconds', 15));
    }

    private function ticketNotificationPayload(User $recipient, SupportTicket $ticket, NotificationSender $sender, string $type): array
    {
        $locale = $this->notificationLocale($recipient, $ticket);

        return [
            'sender_type' => $sender->isAssistant() ? Notification::SENDER_TYPE_SYSTEM : User::class,
            'sender_id' => $sender->id(),
            'type' => $type,
            'title' => __('support.notifications.closed_title', locale: $locale),
            'message' => __('support.notifications.closed_message', [
                'number' => $ticket->number ?: $ticket->public_id,
                'subject' => e($ticket->subject),
            ], $locale),
            'message_key' => null,
            'params' => [
                'context' => 'support-closed',
                'ticket_public_id' => (string) $ticket->public_id,
                'ticket_id' => (int) $ticket->getKey(),
                'name' => trim((string) ($recipient->name ?: $recipient->username ?: '')),
                'thanks' => __('notifications.common.thanks_service', [], $locale),
            ],
            'link' => $this->ticketLink($ticket, $recipient),
            'created_at' => now(),
        ];
    }

    private function ticketThreadNotificationPayload(
        User $recipient,
        SupportTicket $ticket,
        NotificationSender $sender,
        string $type,
        int $unreadCount,
    ): array {
        $locale = $this->notificationLocale($recipient, $ticket);
        $senderIsStaff = $sender->user === null
            || ($this->canReplyAsStaff($sender->user) && (int) $ticket->user_id !== (int) $sender->user->getKey());
        $count = max(1, $unreadCount);
        $titleKey = $senderIsStaff
            ? 'support.notifications.thread_staff_title'
            : 'support.notifications.thread_user_title';
        $messageKey = $senderIsStaff
            ? 'support.notifications.thread_staff_message'
            : 'support.notifications.thread_user_message';

        return [
            'sender_type' => $sender->isAssistant() ? Notification::SENDER_TYPE_SYSTEM : User::class,
            'sender_id' => $sender->id(),
            'type' => $type,
            'title' => trans_choice($titleKey, $count, ['count' => $count], $locale),
            'message' => trans_choice($messageKey, $count, [
                'count' => $count,
                'number' => $ticket->number ?: $ticket->public_id,
                'subject' => e($ticket->subject),
            ], $locale),
            'message_key' => null,
            'params' => [
                'context' => 'support-thread',
                'ticket_public_id' => (string) $ticket->public_id,
                'ticket_id' => (int) $ticket->getKey(),
                'last_message_id' => null,
                'unread_count' => $count,
                'name' => trim((string) ($recipient->name ?: $recipient->username ?: '')),
                'thanks' => __('notifications.common.thanks_service', [], $locale),
            ],
            'link' => $this->ticketLink($ticket, $recipient),
            'created_at' => now(),
        ];
    }

    private function ticketAssignmentNotificationPayload(
        User $recipient,
        SupportTicket $ticket,
        User $sender,
    ): array {
        $locale = $this->notificationLocale($recipient, $ticket);

        return [
            'sender_type' => User::class,
            'sender_id' => $sender->getKey(),
            'type' => 'info',
            'title' => __('support.notifications.assignment_title', locale: $locale),
            'message' => __('support.notifications.assignment_message', [
                'number' => $ticket->number ?: $ticket->public_id,
                'subject' => e($ticket->subject),
            ], $locale),
            'message_key' => null,
            'params' => [
                'context' => 'support-assignment',
                'ticket_public_id' => (string) $ticket->public_id,
                'ticket_id' => (int) $ticket->getKey(),
                'name' => trim((string) ($recipient->name ?: $recipient->username ?: '')),
                'thanks' => __('notifications.common.thanks_service', [], $locale),
            ],
            'link' => $this->ticketLink($ticket, $recipient),
            'created_at' => now(),
        ];
    }

    private function notificationLocale(User $recipient, SupportTicket $ticket): string
    {
        $recipientLocale = Localization::normalize($recipient->preferredLocale());

        if (Localization::isEnabled($recipientLocale)) {
            return $recipientLocale;
        }

        $ticketLocale = Localization::normalize((string) $ticket->locale);

        if ((int) $ticket->user_id === (int) $recipient->getKey() && Localization::isEnabled($ticketLocale)) {
            return $ticketLocale;
        }

        return Localization::defaultLocale();
    }

    private function ticketNotificationGroupKey(SupportTicket $ticket): string
    {
        return 'support-thread:ticket:'.$ticket->getKey();
    }

    private function ticketAssignmentNotificationGroupKey(SupportTicket $ticket): string
    {
        return 'support-assignment:ticket:'.$ticket->getKey();
    }

    private function ticketLink(SupportTicket $ticket, ?User $recipient = null): string
    {
        $locale = $recipient instanceof User
            ? $this->notificationLocale($recipient, $ticket)
            : (Localization::normalize((string) $ticket->locale) ?? Localization::defaultLocale());

        return Localization::path('/support/'.$ticket->public_id, $locale);
    }

    private function ticketLinks(SupportTicket $ticket): array
    {
        return collect(Localization::enabledLocales())
            ->push(Localization::normalize($ticket->locale) ?? Localization::defaultLocale())
            ->map(fn (string $locale): string => Localization::path('/support/'.$ticket->public_id, $locale))
            ->unique()
            ->values()
            ->all();
    }

    private function generateTicketNumber(): string
    {
        $prefix = 'SUP-'.now()->format('Ymd').'-';

        do {
            $number = $prefix.str_pad((string) random_int(0, 999999), 6, '0', STR_PAD_LEFT);
        } while (SupportTicket::query()->where('number', $number)->exists());

        return $number;
    }

    private function normalizeCategory(string $category, bool $allowSystemCategory = false): string
    {
        $allowed = $allowSystemCategory ? SupportTicket::allCategories() : SupportTicket::categories();

        return in_array($category, $allowed, true)
            ? $category
            : SupportTicket::CATEGORY_OTHER;
    }

    private function hasAttachments(mixed $attachments): bool
    {
        if ($attachments instanceof EloquentCollection || $attachments instanceof Collection) {
            return $attachments->isNotEmpty();
        }

        return is_array($attachments) && count($attachments) > 0;
    }

    private function assertStaffReplyAllowed(User $actor, bool $asStaff): void
    {
        if ($asStaff && ! $this->canReplyAsStaff($actor)) {
            throw new AuthorizationException;
        }
    }

    private function canReplyAsStaff(User $user): bool
    {
        return $user->hasAdminPermission(config('admin.permissions.support_reply'));
    }

    private function canReceiveAssignments(User $user): bool
    {
        return $this->canReplyAsStaff($user);
    }

    private function isSuperadmin(User $user): bool
    {
        return AdminSupport::isReady()
            && $user->hasRole(config('admin.roles.superadmin'));
    }

    private function staffRole(User $user): string
    {
        if (AdminSupport::isReady() && $user->hasRole(config('admin.roles.operator'))) {
            return SupportMessage::ROLE_OPERATOR;
        }

        return SupportMessage::ROLE_ADMIN;
    }

    private function participantRole(User $user, SupportTicket $ticket): string
    {
        if ((int) $ticket->user_id === (int) $user->getKey() || ! $this->canReplyAsStaff($user)) {
            return SupportMessage::ROLE_USER;
        }

        return $this->staffRole($user);
    }

    private function senderName(SupportMessage $message): string
    {
        if ($message->sender_role === SupportMessage::ROLE_SYSTEM) {
            return __('support.system_sender');
        }

        if ($message->sender_role === SupportMessage::ROLE_ASSISTANT) {
            return __('support.assistant_sender');
        }

        return $message->sender?->name ?: __('support.unknown_sender');
    }

    private function fileSize(int $bytes): string
    {
        if ($bytes < 1024) {
            return $bytes.' B';
        }

        if ($bytes < 1_048_576) {
            return round($bytes / 1024, 1).' KB';
        }

        return round($bytes / 1_048_576, 1).' MB';
    }

    /**
     * @return array<int, int>
     */
    private function staffUserIds(bool $includeViewOnly): array
    {
        if (! AdminSupport::isReady()) {
            return [];
        }

        $cacheKey = sprintf(
            'support:staff-user-ids:%s:v1',
            $includeViewOnly ? 'all' : 'reply'
        );

        return Cache::remember($cacheKey, now()->addSeconds(60), function () use ($includeViewOnly): array {
            $permissionNames = array_values(array_filter([
                config('admin.permissions.support_reply'),
                $includeViewOnly ? config('admin.permissions.support_view') : null,
            ], fn ($value): bool => is_string($value) && $value !== ''));
            $superadminRole = AdminSupport::isReady() ? (string) config('admin.roles.superadmin') : '';

            if ($permissionNames === [] && $superadminRole === '') {
                return [];
            }

            $query = User::query()
                ->select('users.id')
                ->distinct();

            $query->where(function ($staffQuery) use ($permissionNames, $superadminRole): void {
                $hasCondition = false;

                if ($superadminRole !== '') {
                    $staffQuery->whereHas('roles', fn ($roleQuery) => $roleQuery->where('name', $superadminRole));
                    $hasCondition = true;
                }

                if ($permissionNames !== []) {
                    $directPermissions = fn ($permissionQuery) => $permissionQuery->whereIn('name', $permissionNames);

                    if ($hasCondition) {
                        $staffQuery->orWhereHas('permissions', $directPermissions)
                            ->orWhereHas('roles.permissions', $directPermissions);

                        return;
                    }

                    $staffQuery->whereHas('permissions', $directPermissions)
                        ->orWhereHas('roles.permissions', $directPermissions);
                }
            });

            return $query
                ->pluck('users.id')
                ->map(fn ($id): int => (int) $id)
                ->filter(fn (int $id): bool => $id > 0)
                ->values()
                ->all();
        });
    }
}
