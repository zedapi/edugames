<?php

namespace App\Enums;

enum OrganizationSubscriptionStatus: string
{
    case Pending = 'pending';
    case Active = 'active';
    case PastDue = 'past_due';
    case Expired = 'expired';
    case Cancelled = 'cancelled';

    public static function normalize(self|string|null $status): self
    {
        if ($status instanceof self) {
            return $status;
        }

        return match (strtolower(trim((string) $status))) {
            'active' => self::Active,
            'past_due', 'past-due' => self::PastDue,
            'expired' => self::Expired,
            'cancelled', 'canceled' => self::Cancelled,
            default => self::Pending,
        };
    }

    /**
     * @return array<int, string>
     */
    public static function accessGrantingValues(): array
    {
        return [self::Active->value, self::PastDue->value];
    }

    public function grantsAccess(): bool
    {
        return in_array($this, [self::Active, self::PastDue], true);
    }

    public function labelKey(): string
    {
        return 'organization.licence_statuses.'.$this->value;
    }
}
