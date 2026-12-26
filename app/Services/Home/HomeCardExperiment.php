<?php

namespace App\Services\Home;

use App\Http\Middleware\RecordVisitorAnalytics;
use App\Support\GuestBinding;
use Illuminate\Http\Request;

class HomeCardExperiment
{
    public const SUBJECTS_FIXED = 'subjects_fixed';

    public const SUBJECTS_RANDOM = 'subjects_random';

    public const GAMES_FIXED = 'games_fixed';

    public const GAMES_RANDOM = 'games_random';

    public const VARIANTS = [
        self::SUBJECTS_FIXED,
        self::SUBJECTS_RANDOM,
        self::GAMES_FIXED,
        self::GAMES_RANDOM,
    ];

    public const FIVE_GAMES = 'five_games_daily';

    private const ID_PATTERN = '/\A[a-z0-9-]{1,64}\z/';

    public function id(): string
    {
        return trim((string) config('home.cards.experiment.id', ''));
    }

    public function isDaily(): bool
    {
        return trim((string) config('home.cards.layout', '')) === 'daily';
    }

    public function enabled(): bool
    {
        if (! $this->isDaily()) {
            return false;
        }

        if (! (bool) config('home.cards.enabled', false)) {
            return false;
        }

        if (preg_match(self::ID_PATTERN, $this->id()) !== 1 || $this->salt() === '' || ! $this->visitorCookie()) {
            $this->reportMisconfigured();

            return false;
        }

        return true;
    }

    public function browserHashFor(Request $request): ?string
    {
        if (RecordVisitorAnalytics::isBotAgent($request->userAgent())) {
            return null;
        }

        return GuestBinding::existingHash($request->hasSession() ? $request->session() : null);
    }

    public function bindingHashFor(Request $request): ?string
    {
        return $this->enabled() ? $this->browserHashFor($request) : null;
    }

    public function contextSignature(string $json, string $bindingHash): string
    {
        return hash_hmac('sha256', 'home-cards|context|'.$json.'|'.$bindingHash, $this->salt());
    }

    public function browserKey(string $bindingHash): string
    {
        return hash_hmac('sha256', 'home-cards|browser|'.$bindingHash, $this->salt());
    }

    private function salt(): string
    {
        return trim((string) config('home.cards.experiment.salt', ''));
    }

    private function visitorCookie(): bool
    {
        return (bool) config('edugames.analytics.visitor_cookie_enabled', false);
    }

    private function reportMisconfigured(): void
    {
        HomeCardWarning::write('misconfigured', [
            'id_present' => $this->id() !== '',
            'id_valid' => preg_match(self::ID_PATTERN, $this->id()) === 1,
            'salt_present' => $this->salt() !== '',
            'visitor_cookie' => $this->visitorCookie(),
        ]);
    }
}
