<?php

namespace App\Support;

use App\Enums\EmailNotificationCategory;
use App\Models\User;
use Illuminate\Support\Facades\URL;

class EmailUnsubscribeLink
{
    /**
     * Signed and never expiring: an unsubscribe link has to keep working for as
     * long as the message can sit in an inbox, and RFC 8058 one-click posts to
     * exactly this URL without a session or a CSRF token.
     */
    public static function url(User $user, EmailNotificationCategory $category): string
    {
        return URL::signedRoute('email.unsubscribe', [
            'user' => $user->getKey(),
            'category' => $category->value,
        ]);
    }

    /**
     * The mailbox-provider fallback for clients that cannot post. The address is
     * only used when the platform publishes one.
     */
    public static function mailto(EmailNotificationCategory $category): ?string
    {
        $address = trim((string) config('edugames.notifications.email.unsubscribe_mailbox', ''));

        return $address === ''
            ? null
            : 'mailto:'.$address.'?subject='.rawurlencode('unsubscribe:'.$category->value);
    }

    /**
     * @return array<string, string>
     */
    public static function headers(User $user, EmailNotificationCategory $category): array
    {
        if (! $category->isBulk()) {
            return [];
        }

        $targets = ['<'.self::url($user, $category).'>'];
        $mailto = self::mailto($category);

        if ($mailto !== null) {
            $targets[] = '<'.$mailto.'>';
        }

        return [
            'List-Unsubscribe' => implode(', ', $targets),
            'List-Unsubscribe-Post' => 'List-Unsubscribe=One-Click',
            'Precedence' => 'bulk',
            'X-Auto-Response-Suppress' => 'OOF, AutoReply',
        ];
    }
}
