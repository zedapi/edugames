<?php

namespace App\Enums;

enum PaymentStatus: string
{
    case Pending = 'pending';
    case Paid = 'paid';
    case Refunded = 'refunded';
    case Cancelled = 'cancelled';
    case Failed = 'failed';
    case Expired = 'expired';

    public function canTransitionTo(self $next): bool
    {
        return match ($this) {
            self::Pending => in_array($next, [self::Paid, self::Cancelled, self::Failed, self::Expired], true),
            self::Paid => $next === self::Refunded,
            default => false,
        };
    }

    public function shownInOwnerHistory(): bool
    {
        return match ($this) {
            self::Paid, self::Refunded, self::Pending => true,
            self::Cancelled, self::Failed, self::Expired => false,
        };
    }

    /**
     * @return list<string>
     */
    public static function ownerHistoryValues(): array
    {
        return array_values(array_map(
            static fn (self $status): string => $status->value,
            array_filter(self::cases(), static fn (self $status): bool => $status->shownInOwnerHistory()),
        ));
    }
}
