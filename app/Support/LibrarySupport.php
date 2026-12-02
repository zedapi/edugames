<?php

namespace App\Support;

class LibrarySupport
{
    /**
     * The flag is resolved before the readiness read, never after: a gate that ships
     * disabled must cost nothing per request, and `DatabaseReadiness` caches forever.
     */
    public static function isEnabled(): bool
    {
        return ! self::isFrozen()
            && (bool) config('edugames.library.enabled', false)
            && self::isReady();
    }

    public static function isFrozen(): bool
    {
        return (bool) config('edugames.library.frozen', true);
    }

    public static function paidAccessEnabled(): bool
    {
        return (bool) config('edugames.library.paid_access_enabled', false);
    }

    public static function isReady(): bool
    {
        return DatabaseReadiness::tables([
            'library_books',
            'library_book_grades',
            'library_book_events',
            'library_book_saves',
            'library_reading_progress',
        ], 'library');
    }
}
