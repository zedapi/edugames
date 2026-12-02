<?php

namespace App\Enums;

enum SeatStatus: string
{
    case PendingPersonalExpiry = 'pending_personal_expiry';
    case Active = 'active';
    case Suspended = 'suspended';
    case Removed = 'removed';

    public static function normalize(self|string|null $status): self
    {
        if ($status instanceof self) {
            return $status;
        }

        // An unreadable seat state must never read as a live, entitlement-granting
        // seat; the least-privileged case is the only safe fallback.
        return match (strtolower(trim((string) $status))) {
            'pending_personal_expiry' => self::PendingPersonalExpiry,
            'active' => self::Active,
            'suspended' => self::Suspended,
            default => self::Removed,
        };
    }

    /**
     * States that consume a paid seat and therefore hold `held_seat_user_id`.
     *
     * @return array<int, string>
     */
    public static function seatConsumingValues(): array
    {
        return [
            self::PendingPersonalExpiry->value,
            self::Active->value,
            self::Suspended->value,
        ];
    }

    public function consumesSeat(): bool
    {
        return in_array($this, [
            self::PendingPersonalExpiry,
            self::Active,
            self::Suspended,
        ], true);
    }

    public function labelKey(): string
    {
        return 'organization.seat_statuses.'.$this->value;
    }
}
