<?php

namespace App\Services\Home;

use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

final class HomeCardWarning
{
    private const LOG_TTL_SECONDS = 3600;

    /**
     * @param  array<string, mixed>  $context
     */
    public static function write(string $event, array $context = []): void
    {
        $written = request()->attributes;

        if ($written->has('home_cards.'.$event) || self::loggedRecently($event)) {
            return;
        }

        $written->set('home_cards.'.$event, true);

        try {
            Log::warning('home_cards.'.$event, $context);
        } catch (Throwable) {
        }
    }

    private static function loggedRecently(string $event): bool
    {
        try {
            return ! Cache::add('home-cards:'.$event, true, self::LOG_TTL_SECONDS)
                && Cache::has('home-cards:'.$event);
        } catch (Throwable) {
            return false;
        }
    }
}
