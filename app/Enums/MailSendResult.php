<?php

namespace App\Enums;

enum MailSendResult: string
{
    case Sent = 'sent';
    case Blocked = 'blocked';
    case Failed = 'failed';

    public function isSent(): bool
    {
        return $this === self::Sent;
    }

    public function isBlocked(): bool
    {
        return $this === self::Blocked;
    }
}
