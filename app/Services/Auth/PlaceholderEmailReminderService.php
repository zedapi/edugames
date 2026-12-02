<?php

namespace App\Services\Auth;

use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\User;
use App\Support\Localization;
use Illuminate\Support\Facades\Log;
use Throwable;

class PlaceholderEmailReminderService
{
    public const TITLE_KEY = 'notifications.account.placeholder_email_title';

    public const MESSAGE_KEY = 'notifications.account.placeholder_email_message';

    public function remindOnce(User $user): void
    {
        if (! $user->hasPlaceholderEmail() || $this->alreadyReminded($user)) {
            return;
        }

        $locale = $user->preferredLocale();
        $now = now();

        try {
            $notification = Notification::query()->create([
                'sender_type' => Notification::SENDER_TYPE_SYSTEM,
                'type' => 'warning',
                'title' => __(self::TITLE_KEY, [], $locale),
                'message' => __(self::MESSAGE_KEY, [], $locale),
                'message_key' => self::MESSAGE_KEY,
                'params' => [],
                'link' => url(Localization::path('/profile', $locale)).'#email-change',
                'created_at' => $now,
            ]);

            NotificationRecipient::query()->create([
                'notification_id' => $notification->getKey(),
                'user_id' => $user->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (Throwable $e) {
            Log::warning('auth.placeholder_email_reminder_failed', [
                'user_id' => $user->getKey(),
                'exception' => $e::class,
            ]);
        }
    }

    public function dismiss(User $user): void
    {
        NotificationRecipient::query()
            ->where('user_id', $user->getKey())
            ->where('is_delete', false)
            ->whereHas('notification', fn ($query) => $query->where('message_key', self::MESSAGE_KEY))
            ->update(['is_delete' => true, 'read_at' => now(), 'updated_at' => now()]);
    }

    private function alreadyReminded(User $user): bool
    {
        return NotificationRecipient::query()
            ->where('user_id', $user->getKey())
            ->whereHas('notification', fn ($query) => $query->where('message_key', self::MESSAGE_KEY))
            ->exists();
    }
}
