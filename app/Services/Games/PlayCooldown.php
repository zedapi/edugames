<?php

namespace App\Services\Games;

use App\Support\GuestBinding;
use Illuminate\Support\Facades\Cache;
use RuntimeException;
use Throwable;

class PlayCooldown
{
    public function claim(string $subject, ?string $unboundGuest = null): bool
    {
        $seconds = (int) config('edugames.games.play_cooldown_seconds', 60);
        $key = $this->key($subject, $unboundGuest);

        if ($seconds <= 0 || $key === null) {
            return true;
        }

        try {
            return Cache::add($key, 1, now()->addSeconds($seconds));
        } catch (Throwable $exception) {
            report(new RuntimeException('games.play_cooldown_store_failed: '.$exception::class));

            return false;
        }
    }

    public function release(string $subject, ?string $unboundGuest = null): void
    {
        $key = $this->key($subject, $unboundGuest);

        if ($key === null) {
            return;
        }

        try {
            Cache::forget($key);
        } catch (Throwable $exception) {
            report(new RuntimeException('games.play_cooldown_store_failed: '.$exception::class));
        }
    }

    private function key(string $subject, ?string $unboundGuest = null): ?string
    {
        $person = $this->person($unboundGuest);

        return $person === null ? null : 'games:play-cooldown:'.sha1($subject.'|'.$person);
    }

    private function person(?string $unboundGuest): ?string
    {
        $user = request()->user();

        if ($user !== null) {
            return 'u'.$user->getAuthIdentifier();
        }

        $session = request()->hasSession() ? request()->session() : null;

        $binding = GuestBinding::existingHash($session);

        if ($binding !== null) {
            return 'g'.$binding;
        }

        if ($unboundGuest !== null) {
            return $unboundGuest;
        }

        return $session === null ? null : 's'.sha1((string) $session->getId());
    }
}
