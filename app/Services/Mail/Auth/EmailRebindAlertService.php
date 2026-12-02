<?php

namespace App\Services\Mail\Auth;

use App\Mail\Auth\EmailRebindAlertMail;
use App\Models\Notification;
use App\Models\NotificationRecipient;
use App\Models\User;
use App\Support\Localization;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Throwable;

class EmailRebindAlertService
{
    private const TITLE_KEY = 'notifications.account.email_changed_title';

    private const MESSAGE_KEY = 'notifications.account.email_changed_message';

    public function alertPreviousAddress(User $user, string $previousEmail, string $newEmail): void
    {
        $previousEmail = $this->normalize($previousEmail);
        $newEmail = $this->normalize($newEmail);
        $maskedEmail = $this->mask($newEmail);

        if ($previousEmail !== '' && $previousEmail !== $newEmail) {
            $this->queueMail($user, $previousEmail, $maskedEmail);
        }

        $this->raiseAccountAlert($user, $maskedEmail);
    }

    private function queueMail(User $user, string $previousEmail, string $maskedEmail): void
    {
        $locale = $user->preferredLocale();
        $name = trim((string) ($user->name ?: $user->username ?: Str::before($previousEmail, '@')));

        try {
            Mail::to($previousEmail, $name)
                ->locale($locale)
                ->queue(new EmailRebindAlertMail($name, $maskedEmail, $locale));
        } catch (Throwable $e) {
            Log::warning('email rebind alert mail queue failed', [
                'user_id' => $user->getKey(),
                'exception' => $e::class,
            ]);
        }
    }

    private function raiseAccountAlert(User $user, string $maskedEmail): void
    {
        $locale = $user->preferredLocale();
        $params = ['email' => $maskedEmail];
        $now = now();

        try {
            $notification = Notification::query()->create([
                'sender_type' => Notification::SENDER_TYPE_SYSTEM,
                'type' => 'warning',
                'title' => __(self::TITLE_KEY, $params, $locale),
                'message' => __(self::MESSAGE_KEY, $params, $locale),
                'message_key' => self::MESSAGE_KEY,
                'params' => $params,
                'link' => url(Localization::path('/profile', $locale)),
                'created_at' => $now,
            ]);

            NotificationRecipient::query()->create([
                'notification_id' => $notification->getKey(),
                'user_id' => $user->getKey(),
                'created_at' => $now,
                'updated_at' => $now,
            ]);
        } catch (Throwable $e) {
            Log::warning('email rebind account alert failed', [
                'user_id' => $user->getKey(),
                'exception' => $e::class,
            ]);
        }
    }

    private function mask(string $email): string
    {
        $at = strrpos($email, '@');

        if ($at === false || $at === 0) {
            return '***';
        }

        return Str::substr($email, 0, 1).'***'.substr($email, $at);
    }

    private function normalize(string $email): string
    {
        return Str::lower(trim($email));
    }
}
