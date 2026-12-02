<?php

namespace App\Enums;

enum EmailGuardVerdict: string
{
    case Allowed = 'allowed';
    case BlockedTypo = 'blocked_typo';
    case BlockedDead = 'blocked_dead';

    public function isBlocked(): bool
    {
        return $this !== self::Allowed;
    }

    public function reasonCode(): string
    {
        return $this->value;
    }
}
