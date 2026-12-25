<?php

namespace App\Services\Notifications;

use App\Enums\EmailNotificationCategory;
use App\Exceptions\BroadcastBudgetExhausted;
use App\Mail\Notifications\BroadcastNotificationMail;
use App\Models\Notification;
use App\Models\NotificationDeliveryAttempt;
use App\Models\NotificationRecipient;
use App\Models\User;
use App\Services\Mail\EmailDomainGuard;
use App\Support\EmailBounceToken;
use App\Support\EmailUnsubscribeLink;
use App\Support\Localization;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

/**
 * Delivers one admin notification to one recipient's inbox.
 *
 * The consent check runs again here rather than only in the audience query: a
 * broadcast to thirty thousand accounts takes minutes to drain, and an
 * unsubscribe that lands mid-run must stop the mail that has not gone out yet.
 */
class EmailNotificationDeliveryService
{
    private const BACKOFF_SECONDS = [60, 300, 900, 3600];

    public function __construct(
        private readonly BroadcastSendBudget $budget,
        private readonly NotificationService $notifications,
        private readonly EmailAudienceResolver $audience,
        private readonly EmailDomainGuard $domainGuard = new EmailDomainGuard,
    ) {}

    public function sendForRecipientId(int $recipientId): void
    {
        $recipient = NotificationRecipient::query()
            ->with(['notification', 'user'])
            ->where('is_delete', false)
            ->find($recipientId);

        if (! $recipient instanceof NotificationRecipient) {
            $this->suppressUnclaimed($recipientId);

            return;
        }

        $this->sendForRecipient($recipient);
    }

    public function sendForRecipient(NotificationRecipient $recipient): void
    {
        $recipient->loadMissing(['notification', 'user']);
        $notification = $recipient->notification;
        $user = $recipient->user;

        if (! $notification instanceof Notification || ! $user instanceof User) {
            $this->suppressUnclaimed((int) $recipient->getKey());

            return;
        }

        if (! self::isEnabled() || ! self::wantsEmail($notification)) {
            return;
        }

        $category = self::categoryFor($notification);

        if (! $category->isBulk() || ! EmailNotificationCategory::isBroadcastable($category->value)) {
            return;
        }

        $attempt = NotificationDeliveryAttempt::query()->firstOrCreate(
            [
                'notification_recipient_id' => $recipient->getKey(),
                'channel' => NotificationDeliveryAttempt::CHANNEL_EMAIL,
            ],
            [
                'state' => NotificationDeliveryAttempt::STATE_PENDING,
                'context' => [
                    'kind' => 'notification_recipient',
                    'notification_id' => (int) $recipient->notification_id,
                    'category' => $category->value,
                ],
            ],
        );

        if (! NotificationDeliveryAttempt::claim((int) $attempt->getKey())) {
            return;
        }

        $attempt->refresh();

        if (! $this->audience->allows($user, $category)) {
            $attempt->markSuppressed('email_not_permitted');

            return;
        }

        $mail = $this->buildMail($recipient, $user, $category);

        if ($mail === null) {
            $attempt->markSuppressed('empty_message');

            return;
        }

        // A listener drop returns no exception, so an unchecked send would record a
        // blocked recipient as delivered.
        if ($this->domainGuard->isBlocked((string) $user->email)) {
            $attempt->markSuppressed('recipient_blocked');

            return;
        }

        // The warm-up budget counts sends, so it is claimed here and not in the job:
        // a recipient refused for consent, suppression or an empty body must not spend
        // a slot the day's ceiling then denies to somebody who would have received it.
        $retryAfter = $this->budget->claim();

        if ($retryAfter !== null) {
            // A budget refusal is a wait, not a delivery attempt: the claim counter is
            // rolled back so a warm-up ceiling cannot exhaust MAX_ATTEMPTS on its own.
            $attempt->releaseForBudget($retryAfter);

            throw new BroadcastBudgetExhausted($retryAfter);
        }

        try {
            Mail::to($user->email, $user->name)->send($mail);
        } catch (Throwable $exception) {
            $attempt->markFailed('email_send_failed', $this->backoffSeconds($attempt));

            Log::warning('notifications.email.delivery_failed', [
                'delivery_attempt_id' => (int) $attempt->getKey(),
                'notification_recipient_id' => (int) $recipient->getKey(),
                'exception' => $exception::class,
            ]);

            throw $exception;
        }

        $attempt->markSent();
    }

    private function suppressUnclaimed(int $recipientId): void
    {
        NotificationDeliveryAttempt::suppressUnclaimed($recipientId, NotificationDeliveryAttempt::CHANNEL_EMAIL, 'recipient_unavailable');
    }

    private function buildMail(
        NotificationRecipient $recipient,
        User $user,
        EmailNotificationCategory $category,
    ): ?BroadcastNotificationMail {
        $presented = $this->notifications->presentRecipient($recipient) ?? [];
        $subject = trim((string) ($presented['title'] ?? ''));
        // The body is rendered raw into the mail template, so it passes the same href allow-check
        // the web surface applies; `message` is the field that has not been through one.
        $bodyHtml = $this->notifications->sanitizeAnchorHrefs(trim((string) ($presented['message'] ?? '')));
        $bodyText = trim((string) ($presented['messagePlain'] ?? ''));

        if ($subject === '' || ($bodyHtml === '' && $bodyText === '')) {
            return null;
        }

        $locale = Localization::normalize((string) $user->preferredLocale()) ?? Localization::defaultLocale();
        $actionUrl = trim((string) ($presented['targetUrl'] ?? $presented['detailUrl'] ?? ''));

        // A mail client cannot resolve a relative path, and the queue worker runs at the
        // application locale rather than the recipient's, so both are pinned here.
        if ($actionUrl !== '' && preg_match('#^https?://#i', $actionUrl) !== 1) {
            $actionUrl = Localization::appAbsoluteUrl(Localization::path($actionUrl, $locale));
        }

        return new BroadcastNotificationMail(
            subjectLine: $subject,
            preheader: Str::limit($bodyText !== '' ? $bodyText : strip_tags($bodyHtml), 140),
            greeting: __('notifications.email.greeting', ['name' => $user->name], $locale),
            bodyHtml: $bodyHtml !== '' ? $bodyHtml : e($bodyText),
            bodyText: $bodyText !== '' ? $bodyText : trim(strip_tags($bodyHtml)),
            actionUrl: $actionUrl !== '' ? $actionUrl : null,
            actionText: $actionUrl !== '' ? __('notifications.email.open', [], $locale) : null,
            unsubscribeUrl: EmailUnsubscribeLink::url($user, $category),
            contentLocale: $locale,
            category: $category,
            messageId: (string) ($recipient->notification->uuid ?? $recipient->getKey()).'.'.$recipient->getKey(),
            // The bounce token rides along with the unsubscribe headers: this path already
            // holds the User, and `ApplyMailReturnPath` would otherwise look it up again by
            // address once per message. The listener strips it before the message is sent.
            unsubscribeHeaders: array_filter(array_merge(
                EmailUnsubscribeLink::headers($user, $category),
                [EmailBounceToken::CARRIER_HEADER => (string) EmailBounceToken::mint($user)],
            )),
        );
    }

    public static function isEnabled(): bool
    {
        return ! self::isFrozen()
            && (bool) config('edugames.notifications.email.broadcast_enabled', false)
            && self::isReady();
    }

    public static function isFrozen(): bool
    {
        return (bool) config('edugames.notifications.email.broadcast_frozen', true);
    }

    /**
     * A bulk run with no path back for a bounce builds no suppression list: the
     * Return-Path mailbox is what carries a delivery report to the feedback
     * handler and the shared secret is what lets it post. Absent either, the
     * flag alone must not send.
     */
    public static function isReady(): bool
    {
        return filled(config('mail.return_path.address'))
            && filled(config('edugames.notifications.email.webhook_secret'));
    }

    public static function wantsEmail(Notification $notification): bool
    {
        return data_get($notification->params, 'delivery.email') === true;
    }

    public static function categoryFor(Notification $notification): EmailNotificationCategory
    {
        return EmailNotificationCategory::normalize(
            data_get($notification->params, 'delivery.email_category'),
        );
    }

    private function backoffSeconds(NotificationDeliveryAttempt $attempt): int
    {
        return self::BACKOFF_SECONDS[min((int) $attempt->attempts, count(self::BACKOFF_SECONDS) - 1)];
    }
}
