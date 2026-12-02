<?php

namespace App\Enums;

enum SubscriptionStatus: string
{
    case Trialing = 'trialing';
    case Active = 'active';
    case PastDue = 'past_due';
    case Cancelled = 'cancelled';
    case Expired = 'expired';
    case Refunded = 'refunded';

    public static function normalize(self|string|null $status): self
    {
        if ($status instanceof self) {
            return $status;
        }

        // An unreadable subscription state must never read as access-granting;
        // callers that mean "start this live" pass the case explicitly.
        return match (strtolower(trim((string) $status))) {
            'trial', 'trialing' => self::Trialing,
            'active' => self::Active,
            'past_due', 'past-due', 'past due' => self::PastDue,
            'cancelled', 'canceled' => self::Cancelled,
            'refunded', 'refund' => self::Refunded,
            default => self::Expired,
        };
    }

    /**
     * @return array<int, string>
     */
    public static function accessGrantingValues(): array
    {
        return [
            self::Trialing->value,
            self::Active->value,
            self::PastDue->value,
        ];
    }

    /**
     * @return array<int, string>
     */
    public static function terminalValues(): array
    {
        return [
            self::Cancelled->value,
            self::Expired->value,
            self::Refunded->value,
        ];
    }

    public static function labelKey(self|string|null $status): string
    {
        return 'admin.subscriptions.statuses.'.self::normalize($status)->value;
    }

    public function grantsAccess(): bool
    {
        return in_array($this, [
            self::Trialing,
            self::Active,
            self::PastDue,
        ], true);
    }

    public function isTerminal(): bool
    {
        return in_array($this, [
            self::Cancelled,
            self::Expired,
            self::Refunded,
        ], true);
    }
}
