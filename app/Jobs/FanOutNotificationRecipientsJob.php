<?php

namespace App\Jobs;

use App\Enums\EmailNotificationCategory;
use App\Events\UserNotificationsUpdated;
use App\Filament\Resources\Notifications\NotificationResource;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\User;
use App\Services\Notifications\EmailAudienceResolver;
use App\Services\Notifications\EmailNotificationDeliveryService;
use DateTimeInterface;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

class FanOutNotificationRecipientsJob implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    public int $timeout = 60;

    /** @var array<int, int> */
    public array $backoff = [10, 60, 180];

    private const CHUNK_SIZE = 100;

    public function __construct(
        private readonly int $notificationId,
        private readonly string $recipientMode,
        private readonly ?int $recipientUserId,
        private readonly int $actorId,
        private readonly int $afterUserId = 0,
    ) {}

    public function handle(): void
    {
        $notification = Notification::query()->find($this->notificationId);
        $actor = User::query()->find($this->actorId);

        if (! $notification instanceof Notification || ! $actor instanceof User) {
            return;
        }

        $userIds = $this->pageUserIds($actor);

        if ($userIds === []) {
            return;
        }

        DB::transaction(fn () => $this->deliverChunk($userIds, $notification, $notification->created_at ?? now()));

        $this->dispatchPageAfter((int) end($userIds));
    }

    public function failed(?Throwable $exception): void
    {
        $resumedAfterUserId = null;

        try {
            $actor = User::query()->find($this->actorId);
            $userIds = $actor instanceof User && Notification::query()->whereKey($this->notificationId)->exists()
                ? $this->pageUserIds($actor)
                : [];

            if ($userIds !== []) {
                $this->dispatchPageAfter((int) end($userIds));
                $resumedAfterUserId = (int) end($userIds);
            }
        } catch (Throwable $resumeFailure) {
            report($resumeFailure);
        }

        Log::error('notifications.fanout.page_failed', [
            'notification_id' => $this->notificationId,
            'after_user_id' => $this->afterUserId,
            'resumed_after_user_id' => $resumedAfterUserId,
            'exception' => $exception === null ? null : $exception::class,
        ]);
    }

    private function dispatchPageAfter(int $userId): void
    {
        self::dispatch(
            $this->notificationId,
            $this->recipientMode,
            $this->recipientUserId,
            $this->actorId,
            $userId,
        );
    }

    /**
     * @return array<int, int>
     */
    private function pageUserIds(User $actor): array
    {
        return $this->audienceQuery($actor)
            ->where('users.id', '>', $this->afterUserId)
            ->orderBy('users.id')
            ->limit(self::CHUNK_SIZE)
            ->pluck('users.id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();
    }

    private function audienceQuery(User $actor): Builder
    {
        return NotificationResource::recipientQuery($this->recipientMode, $this->recipientUserId, $actor);
    }

    /**
     * @param  array<int, int>  $userIds
     */
    private function deliverChunk(array $userIds, Notification $notification, DateTimeInterface $createdAt): void
    {
        // Resolved once per chunk from the stored notification rather than
        // carried in the job payload: an in-flight chunk must honour the
        // notification as it is now, not as it was when the run started.
        $emailRequested = EmailNotificationDeliveryService::isEnabled()
            && EmailNotificationDeliveryService::wantsEmail($notification);

        $existingUserIds = NotificationRecipient::query()
            ->where('notification_id', $this->notificationId)
            ->whereIn('user_id', $userIds)
            ->pluck('user_id')
            ->map(fn (mixed $id): int => (int) $id)
            ->all();

        $pendingUserIds = array_values(array_diff($userIds, $existingUserIds));

        if ($pendingUserIds === []) {
            return;
        }

        NotificationRecipient::query()->insert(array_map(fn (int $userId): array => [
            'notification_id' => $this->notificationId,
            'user_id' => $userId,
            'created_at' => $createdAt,
        ], $pendingUserIds));

        $recipientIds = NotificationRecipient::query()
            ->where('notification_id', $this->notificationId)
            ->whereIn('user_id', $pendingUserIds)
            ->pluck('id', 'user_id');

        // The in-app audience is the wider set: every account gets the bell, only the
        // eligible ones get mail. Without this the queue carries a job per account that
        // exists only to write a suppressed attempt row, and the number the admin approved
        // and the number that leaves come out of two different rules.
        $mailableUserIds = $emailRequested
            ? $this->mailableUserIds($pendingUserIds, EmailNotificationDeliveryService::categoryFor($notification))
            : [];

        foreach ($pendingUserIds as $userId) {
            $recipientId = (int) ($recipientIds[$userId] ?? 0);

            if ($userId < 1 || $recipientId < 1) {
                continue;
            }

            event(new UserNotificationsUpdated(
                $userId,
                UserNotificationsUpdated::ACTION_CREATED,
                $recipientId,
            ));

            SendBrowserPushForRecipientJob::dispatch($recipientId)->afterCommit();
            SendTelegramForRecipientJob::dispatch($recipientId)->afterCommit();

            if (isset($mailableUserIds[$userId])) {
                SendEmailForRecipientJob::dispatch($recipientId)->afterCommit();
            }
        }
    }

    /**
     * The same rule the admin preview counts with, so the two cannot drift. `allows()` at
     * send time stays the freshness re-check: an account that unsubscribes between this
     * query and the worker picking the job up is still refused there.
     *
     * @param  array<int, int>  $userIds
     * @return array<int, true>
     */
    private function mailableUserIds(array $userIds, EmailNotificationCategory $category): array
    {
        $eligible = app(EmailAudienceResolver::class)
            ->eligible(User::query()->whereIn('users.id', $userIds), $category)
            ->pluck('users.id')
            ->all();

        return array_fill_keys(array_map(static fn (mixed $id): int => (int) $id, $eligible), true);
    }
}
