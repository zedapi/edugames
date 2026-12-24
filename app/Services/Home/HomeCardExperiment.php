<?php

namespace App\Services\Home;

use App\Http\Middleware\RecordVisitorAnalytics;
use App\Support\GuestBinding;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Throwable;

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

    private const ID_PATTERN = '/\A[a-z0-9-]{1,64}\z/';

    private const MISCONFIGURED_LOG_TTL_SECONDS = 3600;

    public function id(): string
    {
        return trim((string) config('home.cards.experiment.id', ''));
    }

    public function enabled(): bool
    {
        if (! (bool) config('home.cards.enabled', false)) {
            return false;
        }

        if (preg_match(self::ID_PATTERN, $this->id()) !== 1 || $this->salt() === '') {
            $this->reportMisconfigured();

            return false;
        }

        return true;
    }

    public function bindingHashFor(Request $request): ?string
    {
        if (! $this->enabled() || RecordVisitorAnalytics::isBotAgent($request->userAgent())) {
            return null;
        }

        return GuestBinding::existingHash($request->hasSession() ? $request->session() : null);
    }

    public function variantFor(string $bindingHash): string
    {
        return self::VARIANTS[$this->draw('group|'.$this->id().'|'.$bindingHash) % count(self::VARIANTS)];
    }

    /**
     * @return list<int>
     */
    public function orderFor(string $bindingHash, CarbonImmutable $day, int $count): array
    {
        $positions = $count > 0 ? range(0, $count - 1) : [];
        $seed = 'order|'.$this->id().'|'.$bindingHash.'|'.$day->format('Y-m-d').'|';

        for ($i = $count - 1; $i > 0; $i--) {
            $j = $this->draw($seed.$i) % ($i + 1);
            [$positions[$i], $positions[$j]] = [$positions[$j], $positions[$i]];
        }

        return $positions;
    }

    public function contextSignature(string $json, string $bindingHash): string
    {
        return hash_hmac('sha256', 'home-cards|context|'.$json.'|'.$bindingHash, $this->salt());
    }

    public function browserKey(string $bindingHash): string
    {
        return hash_hmac('sha256', 'home-cards|browser|'.$bindingHash, $this->salt());
    }

    private function draw(string $message): int
    {
        return (int) hexdec(substr(hash_hmac('sha256', 'home-cards|'.$message, $this->salt()), 0, 8));
    }

    private function salt(): string
    {
        return trim((string) config('home.cards.experiment.salt', ''));
    }

    private function reportMisconfigured(): void
    {
        try {
            if (! Cache::add('home-cards:misconfigured', true, self::MISCONFIGURED_LOG_TTL_SECONDS)) {
                return;
            }

            Log::warning('home_cards.misconfigured', [
                'id_present' => $this->id() !== '',
                'id_valid' => preg_match(self::ID_PATTERN, $this->id()) === 1,
                'salt_present' => $this->salt() !== '',
            ]);
        } catch (Throwable) {
        }
    }
}
