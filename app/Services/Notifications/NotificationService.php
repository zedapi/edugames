<?php

namespace App\Services\Notifications;

use App\Events\UserNotificationsUpdated;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\SupportTicket;
use App\Models\User;
use App\Services\Auth\DeviceSessionService;
use App\Support\Localization;
use App\Support\Money;
use App\Support\NotificationLink;
use App\Support\UserProfileData;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Http\Request;
use Illuminate\Pagination\LengthAwarePaginator;
use Illuminate\Support\Carbon;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class NotificationService
{
    /**
     * @var array<int, true>
     */
    private array $dedupedSupportNotificationUsers = [];

    public function __construct(
        private readonly DeviceSessionService $devices,
        private readonly Request $request,
    ) {}

    public function recentForUser(User $user, int $limit = 5): array
    {
        $this->dedupeUnreadSupportNotificationsForUserId((int) $user->getKey());

        $recipients = $this->baseQuery($user)
            ->limit($limit)
            ->get();

        return $this->presentRecipients($recipients, $user);
    }

    public function presentRecipient(NotificationRecipient $recipient): ?array
    {
        $recipient->loadMissing(['notification', 'user']);

        return $this->presentRecipients(collect([$recipient]), $recipient->user)[0] ?? null;
    }

    public function presentRecipientById(int $recipientId): ?array
    {
        $recipient = NotificationRecipient::query()
            ->with(['notification', 'user'])
            ->where('is_delete', false)
            ->find($recipientId);

        if (! $recipient) {
            return null;
        }

        return $this->presentRecipient($recipient);
    }

    public function paginateForUser(User $user, int $perPage = 15): LengthAwarePaginator
    {
        $this->dedupeUnreadSupportNotificationsForUserId((int) $user->getKey());

        $notifications = $this->baseQuery($user)
            ->paginate($perPage)
            ->withQueryString();

        $notifications->setCollection(
            collect($this->presentRecipients($notifications->getCollection(), $user))
        );

        return $notifications;
    }

    public function totalCount(User $user): int
    {
        $this->dedupeUnreadSupportNotificationsForUserId((int) $user->getKey());

        $query = NotificationRecipient::query()
            ->join('notifications', 'notifications.id', '=', 'notification_recipients.notification_id')
            ->where('notification_recipients.user_id', $user->getKey())
            ->where('notification_recipients.is_delete', false)
            ->whereNotNull('notifications.uuid');

        $this->excludeOriginSession($query, $user);

        return $query->count('notification_recipients.id');
    }

    public function totalCountByUserId(int $userId): int
    {
        $this->dedupeUnreadSupportNotificationsForUserId($userId);

        return NotificationRecipient::query()
            ->join('notifications', 'notifications.id', '=', 'notification_recipients.notification_id')
            ->where('notification_recipients.user_id', $userId)
            ->where('notification_recipients.is_delete', false)
            ->whereNotNull('notifications.uuid')
            ->count('notification_recipients.id');
    }

    public function unreadCount(User $user): int
    {
        $this->dedupeUnreadSupportNotificationsForUserId((int) $user->getKey());

        $query = NotificationRecipient::query()
            ->join('notifications', 'notifications.id', '=', 'notification_recipients.notification_id')
            ->where('notification_recipients.user_id', $user->getKey())
            ->where('notification_recipients.is_delete', false)
            ->whereNull('notification_recipients.read_at')
            ->whereNotNull('notifications.uuid');

        $this->excludeOriginSession($query, $user);

        return $query->count('notification_recipients.id');
    }

    public function unreadCountByUserId(int $userId): int
    {
        $this->dedupeUnreadSupportNotificationsForUserId($userId);

        return NotificationRecipient::query()
            ->join('notifications', 'notifications.id', '=', 'notification_recipients.notification_id')
            ->where('notification_recipients.user_id', $userId)
            ->where('notification_recipients.is_delete', false)
            ->whereNull('notification_recipients.read_at')
            ->whereNotNull('notifications.uuid')
            ->count('notification_recipients.id');
    }

    public function notificationUuidByRecipientId(int $recipientId): ?string
    {
        $recipient = NotificationRecipient::query()
            ->with('notification:id,uuid')
            ->find($recipientId);

        $uuid = $recipient?->notification?->uuid;

        return is_string($uuid) && $uuid !== '' ? $uuid : null;
    }

    public function targetDeviceIdsByRecipientId(int $recipientId): array
    {
        return DB::table('notification_recipient_session_targets')
            ->where('notification_recipient_id', $recipientId)
            ->orderBy('user_device_id')
            ->pluck('user_device_id')
            ->map(fn ($deviceId): int => (int) $deviceId)
            ->all();
    }

    public function audienceCountsByDeviceId(int $userId): array
    {
        $deviceIds = DB::table('user_devices')
            ->where('user_id', $userId)
            ->whereNull('revoked_at')
            ->orderBy('id')
            ->pluck('id')
            ->map(fn ($deviceId): int => (int) $deviceId)
            ->all();

        if ($deviceIds === []) {
            return [];
        }

        $genericQuery = DB::table('notification_recipients')
            ->join('notifications', 'notifications.id', '=', 'notification_recipients.notification_id')
            ->where('notification_recipients.user_id', $userId)
            ->where('notification_recipients.is_delete', false)
            ->whereNotNull('notifications.uuid');

        $this->whereGenericAudience($genericQuery);

        $generic = $genericQuery
            ->selectRaw('COUNT(notification_recipients.id) as total_count')
            ->selectRaw('SUM(CASE WHEN notification_recipients.read_at IS NULL THEN 1 ELSE 0 END) as unread_count')
            ->first();

        $targetedQuery = DB::table('notification_recipient_session_targets')
            ->join(
                'notification_recipients',
                'notification_recipients.id',
                '=',
                'notification_recipient_session_targets.notification_recipient_id',
            )
            ->join('notifications', 'notifications.id', '=', 'notification_recipients.notification_id')
            ->where('notification_recipients.user_id', $userId)
            ->where('notification_recipients.is_delete', false)
            ->whereNotNull('notifications.uuid')
            ->whereIn('notification_recipient_session_targets.user_device_id', $deviceIds);

        $this->whereSessionTargetedAudience($targetedQuery);

        $targeted = $targetedQuery
            ->groupBy('notification_recipient_session_targets.user_device_id')
            ->select('notification_recipient_session_targets.user_device_id')
            ->selectRaw('COUNT(notification_recipients.id) as total_count')
            ->selectRaw('SUM(CASE WHEN notification_recipients.read_at IS NULL THEN 1 ELSE 0 END) as unread_count')
            ->get()
            ->keyBy(fn (object $row): int => (int) $row->user_device_id);

        $genericTotal = (int) ($generic->total_count ?? 0);
        $genericUnread = (int) ($generic->unread_count ?? 0);

        return collect($deviceIds)
            ->mapWithKeys(function (int $deviceId) use ($targeted, $genericTotal, $genericUnread): array {
                $sessionCounts = $targeted->get($deviceId);

                return [
                    (string) $deviceId => [
                        'unreadCount' => $genericUnread + (int) ($sessionCounts->unread_count ?? 0),
                        'totalCount' => $genericTotal + (int) ($sessionCounts->total_count ?? 0),
                    ],
                ];
            })
            ->all();
    }

    public function markAllAsRead(User $user): int
    {
        // Set-based update: never materialise every unread recipient just to
        // collect ids. Mirrors baseQuery()'s filters without its ordering/eager
        // load so the UPDATE stays portable (no ORDER BY / eager rows).
        $query = $user->notificationRecipients()
            ->where('is_delete', false)
            ->whereNull('read_at')
            ->whereHas('notification', fn (Builder $query) => $query->whereNotNull('uuid'));

        $this->excludeOriginSession($query, $user);

        [$updated, $notificationUuids] = DB::transaction(function () use ($query): array {
            $notificationUuids = (clone $query)
                ->join('notifications', 'notifications.id', '=', 'notification_recipients.notification_id')
                ->lockForUpdate()
                ->pluck('notifications.uuid')
                ->filter(fn ($uuid): bool => is_string($uuid) && $uuid !== '')
                ->unique()
                ->values()
                ->all();

            if ($notificationUuids === []) {
                return [0, []];
            }

            $updated = $query->update([
                'read_at' => now(),
                'group_key' => null,
                'unread_count' => 0,
                'updated_at' => now(),
            ]);

            return [$updated, $notificationUuids];
        });

        if ($updated === 0) {
            return 0;
        }

        event(new UserNotificationsUpdated(
            (int) $user->getKey(),
            UserNotificationsUpdated::ACTION_READ_ALL,
            null,
            $notificationUuids,
        ));

        return $updated;
    }

    public function getByUuidForUser(User $user, string $uuid): array
    {
        $recipient = $this->ownerScopedRecipientByUuid($user, $uuid);

        $this->markRecipientAsRead($recipient);

        return $this->presentRecipients(collect([$recipient]), $user)[0];
    }

    public function deleteForUser(User $user, string $uuid): void
    {
        $recipient = $this->ownerScopedRecipientByUuid($user, $uuid);

        $recipient->forceFill([
            'is_delete' => true,
            'group_key' => null,
            'unread_count' => 0,
            'updated_at' => now(),
        ])->save();

        event(new UserNotificationsUpdated(
            (int) $user->getKey(),
            UserNotificationsUpdated::ACTION_DELETED,
            (int) $recipient->getKey(),
            notificationUuids: [(string) $recipient->notification->uuid],
            excludedDeviceId: $recipient->origin_user_device_id
                ? (int) $recipient->origin_user_device_id
                : null,
            sessionTargeted: $recipient->hasSessionTargetedAudience(),
        ));
    }

    private function ownerScopedRecipientByUuid(User $user, string $uuid): NotificationRecipient
    {
        // Owner-scoped, WITHOUT origin exclusion: the detail page and delete are
        // direct owner actions, not list/dropdown presentation. Origin exclusion
        // (tasks.md) covers realtime, counts, list, dropdown, and push only, so
        // applying it here would 404 the owner on their own notification opened
        // directly by URL (e.g. an origin-only or session-targeted alert).
        return NotificationRecipient::query()
            ->with('notification')
            ->where('user_id', $user->getKey())
            ->where('is_delete', false)
            ->whereHas('notification', fn (Builder $query) => $query->whereNotNull('uuid')->where('uuid', $uuid))
            ->orderByDesc('notification_recipients.id')
            ->firstOrFail();
    }

    private function baseQuery(User $user): HasMany
    {
        $relation = $user->notificationRecipients();
        $relation->with('notification')
            ->where('is_delete', false)
            ->whereHas('notification', fn (Builder $query) => $query->whereNotNull('uuid'))
            ->orderByDesc('notification_recipients.created_at')
            ->orderByDesc('notification_recipients.id');

        $this->excludeOriginSession($relation, $user);

        return $relation;
    }

    private function presentRecipients(Collection $recipients, ?User $viewer = null): array
    {
        $senders = $this->senderUsers($recipients);
        $supportTickets = $this->supportTickets($recipients);

        return $recipients
            ->filter(fn ($recipient) => $recipient instanceof NotificationRecipient && $recipient->notification instanceof Notification)
            ->map(function (NotificationRecipient $recipient) use ($senders, $supportTickets, $viewer): array {
                $notification = $recipient->notification;
                $sender = $senders->get($this->senderUserId($notification));
                $senderKind = $this->senderKind($notification);
                $localizedSupport = $this->localizedSupportNotification($recipient, $notification, $supportTickets, $viewer);
                $localizedKeyed = $localizedSupport === null ? $this->localizedKeyedNotification($notification, $viewer) : null;
                $message = $localizedSupport['message'] ?? $localizedKeyed['message'] ?? $this->messageText($notification);
                $createdAt = ($recipient->created_at ?? $notification->created_at)?->copy()->timezone(config('app.timezone'));
                $type = $this->normalizeType($notification->type);
                $useAvatar = $senderKind === 'user';

                return [
                    'uuid' => (string) $notification->uuid,
                    'title' => $localizedSupport['title'] ?? $localizedKeyed['title'] ?? $this->titleText($notification, $message),
                    'message' => $message,
                    'messageHtml' => $this->messageHtml($message),
                    'messagePlain' => $this->messagePlain($message),
                    'preview' => $this->previewText($message),
                    'previewHtml' => $this->previewHtml($message),
                    'dropdownPreview' => $this->previewText($message, 72),
                    'dropdownPreviewHtml' => $this->previewHtml($message),
                    'type' => $type,
                    'typeLabel' => __('notifications.types.'.$type),
                    'senderName' => $sender?->name ?: $this->fallbackSenderName($senderKind),
                    'senderKind' => $senderKind,
                    'senderIsVerified' => $sender !== null && (bool) $sender->is_verified,
                    'senderIcon' => $this->senderIcon($senderKind),
                    'senderAvatarUrl' => $useAvatar ? ($sender ? UserProfileData::avatarUrl($sender) : UserProfileData::defaultAvatarUrl()) : null,
                    // The resolver is self-scoped: it ignores its {user} segment and answers with
                    // the caller's own avatar. Emitting it for anyone but the viewer published
                    // that account's internal id and refreshed the wrong face.
                    'senderAvatarRefreshUrl' => $useAvatar && $sender && $viewer && (int) $sender->getKey() === (int) $viewer->getKey()
                        ? UserProfileData::avatarRefreshUrl($sender)
                        : null,
                    'isRead' => $recipient->read_at !== null,
                    'unreadCount' => max(0, (int) ($recipient->unread_count ?? ($recipient->read_at === null ? 1 : 0))),
                    'createdAt' => $createdAt,
                    'createdAtHuman' => $this->humanDate($createdAt),
                    'createdAtFull' => $createdAt?->format('d.m.Y H:i'),
                    'detailUrl' => Localization::path('/notifications/'.$notification->uuid),
                    'deleteUrl' => Localization::path('/notifications/'.$notification->uuid),
                    'linkUrl' => $this->linkUrl($notification),
                    'linkLabel' => $this->linkLabel($notification, $viewer),
                    'highlight' => $this->highlight($notification, $viewer),
                    'targetUrl' => $this->targetUrl($notification),
                    'excludedDeviceId' => $recipient->origin_user_device_id
                        ? (int) $recipient->origin_user_device_id
                        : null,
                ];
            })
            ->values()
            ->all();
    }

    private function senderUsers(Collection $recipients): Collection
    {
        $senderIds = $recipients
            ->map(fn ($recipient) => $recipient instanceof NotificationRecipient && $recipient->notification instanceof Notification
                ? $this->senderUserId($recipient->notification)
                : null)
            ->filter()
            ->unique()
            ->values();

        if ($senderIds->isEmpty()) {
            return collect();
        }

        return User::query()
            ->with('profile.avatar')
            ->whereIn('id', $senderIds)
            ->get()
            ->keyBy('id');
    }

    private function supportTickets(Collection $recipients): Collection
    {
        $ticketIds = $recipients
            ->filter(fn ($recipient) => $recipient instanceof NotificationRecipient && $recipient->notification instanceof Notification)
            ->flatMap(function (NotificationRecipient $recipient): array {
                $params = is_array($recipient->notification->params) ? $recipient->notification->params : [];

                return [
                    (int) ($recipient->ticket_id ?? 0),
                    (int) data_get($params, 'ticket_id', 0),
                ];
            })
            ->filter(fn (int $ticketId): bool => $ticketId > 0)
            ->unique()
            ->values();

        if ($ticketIds->isEmpty()) {
            return collect();
        }

        return SupportTicket::query()
            ->whereIn('id', $ticketIds)
            ->get()
            ->keyBy('id');
    }

    private function localizedKeyedNotification(Notification $notification, ?User $viewer = null): ?array
    {
        $messageKey = trim((string) ($notification->message_key ?? ''));

        if ($messageKey === '' || ! (
            str_starts_with($messageKey, 'notifications.')
            || str_starts_with($messageKey, 'organization.notifications.')
        )) {
            return null;
        }

        $locale = $this->notificationLocale($viewer);
        $params = $this->translationReplacements($notification, $locale);

        // A row stores the params its copy named on the day it was written, so a placeholder added
        // to that copy later would print raw in front of the reader. The two the billing copy adds
        // are derivable from the reader and the locale, so they are filled rather than left bare.
        $params += [
            'name' => trim((string) ($viewer?->name ?: $viewer?->username ?: '')),
            'support_url' => Localization::appAbsoluteUrl(Localization::path('/support', $locale)),
        ];
        // Unlike the event facts, this is a locale-dependent closing and must follow a later
        // language switch even when a newer row already stored its original rendering.
        $params['thanks'] = __($this->gratitudeKeyForMessage($messageKey), [], $locale);

        $markupParams = $this->escapeReplacements($params);
        $message = __($messageKey, $markupParams, $locale);

        if ($message === $messageKey) {
            $message = __($messageKey, $markupParams, 'en');
        }

        if ($message === $messageKey) {
            return null;
        }

        // Most keyed notifications use *_message, while organization notifications use the
        // message key itself and keep the title at <key>_title.
        $titleKey = str_ends_with($messageKey, '_message')
            ? (string) preg_replace('/(_payment)?_message$/', '_title', $messageKey)
            : $messageKey.'_title';
        $title = ($titleKey !== $messageKey) ? __($titleKey, $params, $locale) : $messageKey;

        if ($title === $titleKey) {
            $title = __($titleKey, $params, 'en');
        }

        return [
            'title' => ($title !== $titleKey && $title !== '') ? $title : null,
            'message' => $this->normalizeMessageFormatting($message),
        ];
    }

    private function localizedSupportNotification(
        NotificationRecipient $recipient,
        Notification $notification,
        Collection $supportTickets,
        ?User $viewer = null,
    ): ?array {
        $params = is_array($notification->params) ? $notification->params : [];
        $context = (string) data_get($params, 'context', '');

        if (! in_array($context, ['support-thread', 'support-assignment', 'support-closed'], true)) {
            return null;
        }

        $ticketId = (int) ($recipient->ticket_id ?: data_get($params, 'ticket_id', 0));

        if ($ticketId < 1) {
            return null;
        }

        $ticket = $supportTickets->get($ticketId);

        if (! $ticket instanceof SupportTicket) {
            return null;
        }

        $viewerId = (int) ($viewer?->getKey() ?: $recipient->user_id);
        $locale = $this->notificationLocale($viewer ?? $recipient->user);
        $ticketUser = $viewer ?? $recipient->user;
        $ticketParams = [
            'count' => max(1, (int) ($recipient->unread_count ?: data_get($params, 'unread_count', 1))),
            'number' => $ticket->number ?: $ticket->public_id,
            'subject' => $ticket->subject,
            'name' => trim((string) ($ticketUser?->name ?: $ticketUser?->username ?: '')),
            'thanks' => __('notifications.common.thanks_service', [], $locale),
        ];

        if ($context === 'support-thread') {
            $recipientIsTicketOwner = $viewerId > 0 && (int) $ticket->user_id === $viewerId;
            $titleKey = $recipientIsTicketOwner
                ? 'support.notifications.thread_staff_title'
                : 'support.notifications.thread_user_title';
            $messageKey = $recipientIsTicketOwner
                ? 'support.notifications.thread_staff_message'
                : 'support.notifications.thread_user_message';
            $count = max(1, (int) $ticketParams['count']);

            return [
                'title' => trans_choice($titleKey, $count, $ticketParams, $locale),
                'message' => trans_choice($messageKey, $count, $this->escapeReplacements($ticketParams), $locale),
            ];
        }

        $titleKey = $context === 'support-assignment'
            ? 'support.notifications.assignment_title'
            : 'support.notifications.closed_title';
        $messageKey = $context === 'support-assignment'
            ? 'support.notifications.assignment_message'
            : 'support.notifications.closed_message';

        return [
            'title' => __($titleKey, [], $locale),
            'message' => __($messageKey, $this->escapeReplacements($ticketParams), $locale),
        ];
    }

    private function notificationLocale(?User $user): string
    {
        if ($user instanceof User) {
            $preferredLocale = Localization::normalize($user->preferredLocale());

            if (Localization::isEnabled($preferredLocale)) {
                return $preferredLocale;
            }
        }

        return Localization::defaultLocale();
    }

    private function senderUserId(Notification $notification): ?int
    {
        $senderType = trim((string) ($notification->sender_type ?? ''));
        $baseType = Str::lower(class_basename($senderType));

        if ($senderType === User::class || $senderType === 'user' || $baseType === 'user') {
            $senderId = (int) ($notification->sender_id ?? 0);

            return $senderId > 0 ? $senderId : null;
        }

        return null;
    }

    private function senderKind(Notification $notification): string
    {
        $senderType = trim((string) ($notification->sender_type ?? ''));
        $baseType = Str::lower(class_basename($senderType));

        return match ($baseType) {
            'admin' => 'admin',
            'operator' => 'operator',
            'user' => 'user',
            default => $this->senderUserId($notification) ? 'user' : 'system',
        };
    }

    private function fallbackSenderName(string $senderKind): string
    {
        return match ($senderKind) {
            'admin' => __('notifications.senders.admin'),
            'operator' => __('notifications.senders.operator'),
            'user' => __('notifications.senders.user'),
            default => __('notifications.senders.system'),
        };
    }

    private function senderIcon(string $senderKind): string
    {
        return match ($senderKind) {
            'user' => 'user-profile',
            'admin' => 'admin-panel',
            'operator' => 'shield-check',
            default => 'notification',
        };
    }

    private function messageText(Notification $notification): ?string
    {
        $message = $this->normalizeMessageFormatting((string) ($notification->message ?? ''));

        if ($message !== '') {
            return $message;
        }

        $messageKey = trim((string) ($notification->message_key ?? ''));

        if ($messageKey === '') {
            return null;
        }

        $translated = __($messageKey, $this->escapeReplacements($this->translationReplacements($notification, app()->getLocale())));

        return $translated === $messageKey ? null : $this->normalizeMessageFormatting($translated);
    }

    /**
     * `params` also carries structural metadata (template, audience, delivery),
     * and the translator only accepts scalar replacements.
     *
     * The money sentences gained a `:currency` placeholder when the international rail was
     * priced in dollars. Every row written before that names an amount and no currency, and
     * it was soum, so the unit is filled here rather than printed raw in front of a reader
     * of an older confirmation.
     *
     * @return array<string, scalar>
     */
    private function translationReplacements(Notification $notification, ?string $locale = null): array
    {
        $params = is_array($notification->params) ? $notification->params : [];
        $params = array_filter($params, static fn ($value): bool => is_scalar($value));

        $code = strtoupper(trim((string) ($params['currency_code'] ?? '')));

        if ($code !== '') {
            // The row stores both: the word it was written with, so the stored copy stays
            // reproducible from its own params, and the code, which is what a reader at
            // another locale resolves its own word from.
            $params['currency'] = Money::currencyLabel($code, $locale);
        } elseif (array_key_exists('amount', $params) && ! array_key_exists('currency', $params)) {
            // A row written before the placeholder existed names no code either, and it was
            // soum.
            $params['currency'] = Money::currencyLabel('UZS', $locale);
        }

        return $params;
    }

    /**
     * @param  array<string, scalar>  $replacements
     * @return array<string, scalar>
     */
    private function escapeReplacements(array $replacements): array
    {
        return array_map(
            static fn ($value) => is_string($value) ? htmlspecialchars($value, ENT_NOQUOTES | ENT_SUBSTITUTE, 'UTF-8') : $value,
            $replacements,
        );
    }

    private function gratitudeKeyForMessage(string $messageKey): string
    {
        return match (true) {
            str_contains($messageKey, 'payment_success_extended_message') => 'notifications.common.thanks_support',
            str_contains($messageKey, 'payment_success_started_message') => 'notifications.common.thanks_choice',
            str_contains($messageKey, 'subscription_granted') => 'notifications.common.thanks_service',
            default => 'notifications.common.thanks_service',
        };
    }

    private function titleText(Notification $notification, ?string $message): string
    {
        $title = trim((string) ($notification->title ?? ''));

        if ($title !== '') {
            return $title;
        }

        if ($message) {
            return Str::limit($this->decodeEntities($this->plainText($message)), 80);
        }

        return __('notifications.untitled');
    }

    private function previewText(?string $message, int $limit = 120): ?string
    {
        if (! $message) {
            return null;
        }

        $lines = collect(preg_split('/\\n/u', $this->normalizeMessageFormatting($message)) ?: [])
            ->map(fn (string $line): string => $this->decodeEntities($this->plainText($line)))
            ->filter()
            ->values();

        if ($lines->isEmpty()) {
            return null;
        }

        $preview = $this->isAddressLine((string) $lines->first()) && $lines->count() > 1
            ? (string) $lines->get(1)
            : (string) $lines->first();

        return Str::limit($preview, $limit);
    }

    private function isAddressLine(string $line): bool
    {
        return preg_match('/^(Assalomu alaykum|Hello|Здравствуйте|Hola|Guten Tag),?\\s+[^.!?]+$/u', trim($line)) === 1;
    }

    private function previewHtml(?string $message): ?string
    {
        if (! $message) {
            return null;
        }

        foreach (preg_split("/\n/u", $this->normalizeMessageFormatting($message)) ?: [] as $line) {
            $html = $this->sanitizeInlineHtml(trim($line));

            if ($this->plainText($html) !== '') {
                return $html;
            }
        }

        return null;
    }

    private function messageHtml(?string $message): ?string
    {
        if (! $message) {
            return null;
        }

        $paragraphs = collect(preg_split("/\n/u", $this->normalizeMessageFormatting($message)) ?: [])
            ->map(fn (string $line): string => $this->sanitizeInlineHtml(trim($line)))
            ->filter(fn (string $line): bool => $this->plainText($line) !== '')
            ->map(fn (string $line): string => '<p>'.$line.'</p>')
            ->values()
            ->all();

        return $paragraphs === [] ? null : implode('', $paragraphs);
    }

    private function messagePlain(?string $message): ?string
    {
        if (! $message) {
            return null;
        }

        $lines = collect(preg_split("/\n/u", $this->normalizeMessageFormatting($message)) ?: [])
            ->map(fn (string $line): string => $this->decodeEntities($this->plainTextWithLinks($line)))
            ->filter()
            ->values()
            ->all();

        return $lines === [] ? null : implode("\n", $lines);
    }

    private function plainText(string $value): string
    {
        return trim((string) preg_replace('/\s+/u', ' ', strip_tags($value)));
    }

    private function decodeEntities(string $value): string
    {
        return html_entity_decode($value, ENT_QUOTES | ENT_HTML5, 'UTF-8');
    }

    private function plainTextWithLinks(string $value): string
    {
        $safe = $this->sanitizeAnchorHrefs($value);
        $expanded = preg_replace_callback(
            '/<a\\b[^>]*href="([^"]*)"[^>]*>(.*?)<\\/a>/isu',
            static function (array $matches): string {
                $label = trim((string) preg_replace('/<[^>]+>/u', '', $matches[2]));
                $href = trim(html_entity_decode($matches[1], ENT_QUOTES | ENT_HTML5, 'UTF-8'));

                return $href !== '' && $href !== '#'
                    ? trim($label).': '.$href
                    : $label;
            },
            $safe,
        );

        return $this->plainText((string) $expanded);
    }

    private function sanitizeInlineHtml(string $value): string
    {
        $html = $this->sanitizeAnchorHrefs(strip_tags($value, '<a><b><strong><code><em><i>'));

        return (string) preg_replace('/<(\/?)(b|strong|code|em|i)\b[^>]*>/i', '<$1$2>', $html);
    }

    /**
     * The single href allow-check for an administrator-authored notification body. The mail channel
     * renders the same string with a wider tag set, so it calls this rather than carrying a second
     * copy of the rule that would be free to drift from this one.
     */
    public function sanitizeAnchorHrefs(string $html): string
    {
        return (string) preg_replace_callback('/<a\b([^>]*)>/i', function (array $matches): string {
            $attributes = (string) ($matches[1] ?? '');
            $href = '#';

            if (preg_match('/href\s*=\s*(["\'])(.*?)\1/i', $attributes, $hrefMatch)) {
                // The browser decodes the attribute exactly once before it normalizes and parses,
                // so the decode is this reader's own step and the rest is the shared rule; e() on
                // output restores the encoding and stops the attribute breakout an unescaped quote
                // would give.
                $candidate = NotificationLink::normalizeForParse(html_entity_decode(
                    (string) $hrefMatch[2],
                    ENT_QUOTES | ENT_HTML5,
                    'UTF-8'
                ));

                if (NotificationLink::isSameOriginPath($candidate) || preg_match('#^https?://#i', $candidate) === 1) {
                    $href = $candidate;
                }
            }

            return '<a href="'.e($href).'" rel="noopener noreferrer">';
        }, $html);
    }

    private function normalizeMessageFormatting(string $value): string
    {
        // Every reader below splits on "\n" and strip_tags() substitutes nothing for a tag, so a
        // block boundary the editor stores without a newline glues two paragraphs into one word.
        $normalized = (string) preg_replace(
            '#<br\s*/?>|</(?:p|div|li|ul|ol|h[1-6]|blockquote|pre|table|tr|td|th)\s*>#i',
            '$0'."\n",
            $value
        );
        $normalized = str_replace(['\\r\\n', '\\n', '\\r', "\r\n", "\r"], "\n", $normalized);
        $normalized = (string) preg_replace("/\n{2,}/", "\n", $normalized);

        return trim($normalized);
    }

    private function humanDate(?Carbon $date): ?string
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

    private function normalizeType(?string $type): string
    {
        return in_array($type, ['success', 'warning', 'error', 'info'], true) ? $type : 'info';
    }

    private function excludeOriginSession(mixed $query, User $user): void
    {
        $currentDeviceId = $this->devices->currentDeviceForRequest($this->request, $user)?->getKey();

        if (! $currentDeviceId) {
            $this->whereGenericAudience($query);

            return;
        }

        $query->where(function ($audience) use ($currentDeviceId): void {
            $audience
                ->where(function ($generic): void {
                    $this->whereGenericAudience($generic);
                })
                ->orWhere(function ($targeted) use ($currentDeviceId): void {
                    $this->whereSessionTargetedAudience($targeted);
                    $targeted->whereExists(function ($target) use ($currentDeviceId): void {
                        $target
                            ->selectRaw('1')
                            ->from('notification_recipient_session_targets')
                            ->whereColumn(
                                'notification_recipient_session_targets.notification_recipient_id',
                                'notification_recipients.id',
                            )
                            ->where(
                                'notification_recipient_session_targets.user_device_id',
                                $currentDeviceId,
                            );
                    });
                });
        });
    }

    /**
     * A session-targeted recipient never falls back to the generic audience:
     * promoting it would republish the owner's own sign-in to every session.
     */
    private function whereGenericAudience(mixed $query): void
    {
        $query
            ->whereNull('notification_recipients.origin_user_device_id')
            ->where('notification_recipients.session_targeted', false);
    }

    private function whereSessionTargetedAudience(mixed $query): void
    {
        $query->where(function ($audience): void {
            $audience
                ->whereNotNull('notification_recipients.origin_user_device_id')
                ->orWhere('notification_recipients.session_targeted', true);
        });
    }

    private function dedupeUnreadSupportNotificationsForUserId(int $userId): void
    {
        if ($userId < 1 || isset($this->dedupedSupportNotificationUsers[$userId])) {
            return;
        }

        $this->dedupedSupportNotificationUsers[$userId] = true;

        $rows = NotificationRecipient::query()
            ->select([
                'notification_recipients.id',
                'notification_recipients.ticket_id',
                'notifications.params as notification_params',
            ])
            ->join('notifications', 'notifications.id', '=', 'notification_recipients.notification_id')
            ->where('notification_recipients.user_id', $userId)
            ->whereNotNull('notification_recipients.ticket_id')
            ->whereNull('notification_recipients.read_at')
            ->where('notification_recipients.is_delete', false)
            ->where(function (Builder $query): void {
                $query->where('notifications.params->context', 'support-thread')
                    ->orWhere('notifications.params->context', 'support-assignment');
            })
            ->orderByDesc('notification_recipients.id')
            ->get();

        if ($rows->isEmpty()) {
            return;
        }

        $duplicateIds = $rows
            ->groupBy(function ($row): string {
                $params = json_decode((string) ($row->notification_params ?? '{}'), true);
                $context = is_array($params) ? (string) ($params['context'] ?? 'support-thread') : 'support-thread';

                return $context.':ticket:'.(int) ($row->ticket_id ?? 0);
            })
            ->flatMap(function (Collection $group): array {
                return $group
                    ->slice(1)
                    ->pluck('id')
                    ->map(fn ($id): int => (int) $id)
                    ->all();
            })
            ->filter(fn (int $id): bool => $id > 0)
            ->values()
            ->all();

        if ($duplicateIds === []) {
            return;
        }

        NotificationRecipient::query()
            ->whereKey($duplicateIds)
            ->update([
                'is_delete' => true,
                'group_key' => null,
                'unread_count' => 0,
                'updated_at' => now(),
            ]);
    }

    private function linkUrl(Notification $notification): ?string
    {
        return NotificationLink::toFrontendUrl($notification->link);
    }

    private function linkLabel(Notification $notification, ?User $viewer = null): string
    {
        $locale = $this->notificationLocale($viewer);
        $messageKey = trim((string) ($notification->message_key ?? ''));

        if ($this->needsRenewalCta($messageKey)) {
            return __('notifications.billing.renew_cta', [], $locale);
        }

        return $this->announcesPlanActivation($notification)
            ? __('notifications.billing.payment_receipt_cta', [], $locale)
            : __('notifications.open_link', [], $locale);
    }

    private function needsRenewalCta(string $messageKey): bool
    {
        return str_starts_with($messageKey, 'notifications.billing.subscription_expiring')
            || str_starts_with($messageKey, 'notifications.billing.subscription_ends_today')
            || str_starts_with($messageKey, 'notifications.billing.subscription_lapsed')
            || str_starts_with($messageKey, 'notifications.billing.subscription_ended')
            || str_starts_with($messageKey, 'notifications.billing.payment_failed')
            || str_starts_with($messageKey, 'notifications.billing.renewal_failed')
            || str_starts_with($messageKey, 'notifications.billing.subscription_renewal_held');
    }

    /**
     * The message keys whose notification opens a plan, and therefore carries the plan card and
     * the payments-history label. One reader for both, so the card and the label cannot drift
     * apart the way they did when each tested the prefix for itself.
     */
    private function announcesPlanActivation(Notification $notification): bool
    {
        $messageKey = trim((string) ($notification->message_key ?? ''));

        foreach (['notifications.billing.payment_success', 'notifications.billing.subscription_granted'] as $prefix) {
            if (str_starts_with($messageKey, $prefix)) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{plan: string, validUntil: ?string, eyebrow: string, ctaLabel: string, ctaUrl: string}|null
     */
    private function highlight(Notification $notification, ?User $viewer = null): ?array
    {
        if (! $this->announcesPlanActivation($notification)) {
            return null;
        }

        $params = $this->translationReplacements($notification);
        $plan = trim((string) ($params['tarifname'] ?? $params['plan'] ?? ''));

        if ($plan === '') {
            return null;
        }

        $locale = $this->notificationLocale($viewer);
        $validUntil = trim((string) ($params['expire_date'] ?? $params['date'] ?? ''));

        // An absent expiry is stored as a dash, which would otherwise print as "- gacha".
        if ($validUntil === '-') {
            $validUntil = '';
        }

        // The row is frozen at payment time, so the strip names the period this payment
        // bought and never the account's current state: a refunded or lapsed subscription
        // would still read "active" here.
        return [
            'plan' => $plan,
            'eyebrow' => __('notifications.billing.premium_eyebrow', [], $locale),
            'validUntil' => $validUntil !== ''
                ? __('notifications.billing.premium_valid_until', ['date' => $validUntil], $locale)
                : null,
            'ctaLabel' => __('notifications.billing.premium_cta', [], $locale),
            'ctaUrl' => Localization::path('/dashboard', $locale),
        ];
    }

    private function targetUrl(Notification $notification): ?string
    {
        return $this->linkUrl($notification)
            ?: (is_string($notification->uuid ?? null) && $notification->uuid !== ''
                ? Localization::path('/notifications/'.$notification->uuid)
                : null);
    }

    private function markRecipientAsRead(NotificationRecipient $recipient): void
    {
        if ($recipient->read_at !== null) {
            return;
        }

        $recipient->forceFill([
            'read_at' => now(),
            'group_key' => null,
            'unread_count' => 0,
            'updated_at' => now(),
        ])->save();
    }
}
