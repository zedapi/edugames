<?php

namespace App\Enums;

enum LibraryAccessLevel: string
{
    case Free = 'free';
    case Paid = 'paid';

    /**
     * An unreadable access level resolves to the restrictive value, never to `free`:
     * a book whose gate cannot be read is not a book that may be handed out.
     */
    public static function normalize(self|string|null $level): self
    {
        if ($level instanceof self) {
            return $level;
        }

        return match (strtolower(trim((string) $level))) {
            'free' => self::Free,
            default => self::Paid,
        };
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }
}
