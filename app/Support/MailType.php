<?php

namespace App\Support;

use Symfony\Component\Mime\Email;

final class MailType
{
    public const HEADER = 'X-EG-Mail-Type';

    public const EXPIRES_HEADER = 'X-EG-Expires-At';

    public const AUTH_CODE = 'auth-code';

    public const TRANSACTIONAL = 'transactional';

    public const BULK = 'bulk';

    public static function stamp(Email $message, string $type, ?int $expiresAt = null): void
    {
        $headers = $message->getHeaders();

        if ($headers->has(self::HEADER)) {
            $headers->remove(self::HEADER);
        }

        $headers->addTextHeader(self::HEADER, $type);

        if ($type !== self::AUTH_CODE || $expiresAt === null) {
            return;
        }

        if ($headers->has(self::EXPIRES_HEADER)) {
            $headers->remove(self::EXPIRES_HEADER);
        }

        $headers->addTextHeader(self::EXPIRES_HEADER, (string) $expiresAt);
    }
}
