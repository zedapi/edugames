<?php

namespace App\Enums;

enum EmailDomainStatus: string
{
    case Ok = 'ok';
    case Dead = 'dead';
    case Unknown = 'unknown';

    public static function normalize(self|string|null $status): self
    {
        if ($status instanceof self) {
            return $status;
        }

        return match (strtolower(trim((string) $status))) {
            'ok' => self::Ok,
            'dead' => self::Dead,
            default => self::Unknown,
        };
    }

    public function isDefinite(): bool
    {
        return $this !== self::Unknown;
    }
}
