<?php

namespace App\Enums;

enum LibraryBookType: string
{
    case Textbook = 'textbook';
    case Workbook = 'workbook';
    case Manual = 'manual';
    case Reference = 'reference';
    case Journal = 'journal';

    public static function tryNormalize(self|string|null $type): ?self
    {
        if ($type instanceof self) {
            return $type;
        }

        return self::tryFrom(strtolower(trim((string) $type)));
    }

    /**
     * @return array<int, string>
     */
    public static function values(): array
    {
        return array_map(static fn (self $case): string => $case->value, self::cases());
    }

    public function label(?string $locale = null): string
    {
        return __('library.types.'.$this->value, [], $locale);
    }
}
