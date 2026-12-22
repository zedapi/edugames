<?php

namespace App\Services\Speech;

use App\Models\ReadingPassage;
use App\Models\User;
use App\Services\Billing\PaidSubscription;

final class ReadAloudAvailability
{
    public const ABSENT = 'absent';

    public const LOCKED = 'locked';

    public const OPEN = 'open';

    /**
     * An unsupported language is absent rather than locked: a plan can be bought, a pack cannot.
     * Everything unreadable fails closed to the least-privileged answer.
     */
    public static function for(ReadingPassage $passage, ?User $user): string
    {
        if (! (bool) config('speech.enabled')) {
            return self::ABSENT;
        }

        $languages = array_map(
            static fn ($language): string => strtolower((string) $language),
            (array) config('speech.languages', []),
        );

        if (! in_array(strtolower((string) $passage->language), $languages, true)) {
            return self::ABSENT;
        }

        return PaidSubscription::held($user) ? self::OPEN : self::LOCKED;
    }
}
