<?php

namespace App\Support;

use PDOException;
use Throwable;

final class SafeExternalFailure
{
    private const REASON_PATTERN = '/^[a-z0-9_.-]{1,64}$/';

    private const SQLSTATE_PATTERN = '/^[0-9A-Z]{5}$/';

    /**
     * @return array{exception: class-string, code?: int, sqlstate?: string, reason?: string}
     */
    public static function context(Throwable $exception): array
    {
        $context = ['exception' => $exception::class];
        $code = $exception->getCode();

        if ($code !== 0 && $code >= -2147483648 && $code <= 2147483647) {
            $context['code'] = $code;
        }

        if ($exception instanceof PDOException && preg_match(self::SQLSTATE_PATTERN, (string) $code) === 1) {
            $context['sqlstate'] = (string) $code;
        }

        $reason = self::reason($exception);

        if ($reason !== null) {
            $context['reason'] = $reason;
        }

        return $context;
    }

    public static function label(Throwable $exception): string
    {
        $class = $exception::class;
        $separator = strrpos($class, '\\');
        $label = $separator === false ? $class : substr($class, $separator + 1);
        $context = self::context($exception);

        if (isset($context['code'])) {
            $label .= ' (code '.$context['code'].')';
        }

        return isset($context['reason']) ? $label.': '.$context['reason'] : $label;
    }

    private static function reason(Throwable $exception): ?string
    {
        if (! $exception instanceof SafeFailureReason) {
            return null;
        }

        $reason = $exception->safeReason();

        return preg_match(self::REASON_PATTERN, $reason) === 1 ? $reason : null;
    }
}
