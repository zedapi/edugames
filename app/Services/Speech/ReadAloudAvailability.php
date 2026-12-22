<?php

namespace App\Services\Speech;

use App\Models\ReadingPassage;
use App\Models\User;
use App\Services\Billing\PaidSubscription;
use App\Services\Reading\ReadingProbeSession;

final class ReadAloudAvailability
{
    public const ABSENT = 'absent';

    public const LOCKED = 'locked';

    public const SPENT = 'spent';

    public const OPEN = 'open';

    /**
     * An unsupported language is absent rather than locked: a plan can be bought, a pack cannot.
     * A reader whose daily allowance no longer covers one run is `spent`, so the refusal arrives in
     * the dialog instead of after a countdown. Everything unreadable fails closed to the
     * least-privileged answer.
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

        if (! PaidSubscription::held($user) || $user === null) {
            return self::LOCKED;
        }

        $longestRun = max(ReadingProbeSession::durations());

        return app(SpeechTokenService::class)->dailySecondsLeft($user) >= $longestRun
            ? self::OPEN
            : self::SPENT;
    }
}
