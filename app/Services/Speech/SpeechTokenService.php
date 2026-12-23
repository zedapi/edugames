<?php

namespace App\Services\Speech;

use App\Models\User;
use App\Services\Games\GameSessionState;
use App\Services\Reading\ReadingProbeSession;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use Throwable;

final class SpeechTokenService
{
    private const RUN_KEY = 'speech:run';

    // A minted token cannot be revoked and opens one live session ever, which the service
    // bounds by its own ceiling rather than by this value: the margin is the window in
    // which the run may open or reopen that socket, not a bound on the audio it carries.
    private const TOKEN_MARGIN_SECONDS = 60;

    public function __construct(private readonly GameSessionState $state) {}

    /**
     * @return array{token: string, expires_at: int}
     */
    public function mint(User $user, string $runToken, int $duration): array
    {
        $reserved = $this->reservation($duration);
        $ttl = $this->ttl($reserved);

        if ($reserved >= $ttl) {
            Log::warning('speech.token.ttl_below_run', ['ttl' => $ttl]);

            throw new SpeechRefused('speech_unavailable', 503);
        }

        $this->claimRun($user, $runToken, $ttl);
        $this->charge($user, $runToken, $reserved);

        try {
            return $this->issue($ttl);
        } catch (SpeechRefused $refused) {
            // Nothing was handed to the reader, so this returns time that bought no
            // credential; the run keeps its claim, because a mint whose answer was lost
            // may still have left one behind.
            $this->uncharge($user, $runToken);

            throw $refused;
        }
    }

    public function release(User $user, string $runToken): void
    {
        $scope = $this->state->userScope((int) $user->getKey());
        $held = $this->state->getIn($scope, self::RUN_KEY);

        if (is_string($held) && hash_equals($held, $runToken)) {
            $this->state->forgetIn($scope, self::RUN_KEY);
        }
    }

    public function dailySecondsLeft(User $user): int
    {
        $scope = $this->state->userScope((int) $user->getKey());

        return max(0, $this->dailyLimit() - (int) $this->state->getIn($scope, $this->dayKey()));
    }

    private function uncharge(User $user, string $runToken): void
    {
        $scope = $this->state->userScope((int) $user->getKey());
        $chargeKey = $this->chargeKey($runToken);

        $this->state->exclusivelyIn($scope, $this->dayKey(), function () use ($scope, $chargeKey): void {
            $reserved = (int) $this->state->getIn($scope, $chargeKey);

            if ($reserved <= 0) {
                return;
            }

            $spent = (int) $this->state->getIn($scope, $this->dayKey());

            $this->state->putIn($scope, $this->dayKey(), max(0, $spent - $reserved), $this->secondsLeftToday());
            $this->state->forgetIn($scope, $chargeKey);
        });
    }

    private function claimRun(User $user, string $runToken, int $ttl): void
    {
        $scope = $this->state->userScope((int) $user->getKey());

        $this->state->exclusivelyIn($scope, self::RUN_KEY, function () use ($scope, $runToken, $ttl): void {
            $held = $this->state->getIn($scope, self::RUN_KEY);

            if (is_string($held) && $held !== '' && ! hash_equals($held, $runToken)) {
                throw new SpeechRefused('speech_session_in_use', 429, 10);
            }

            $this->state->putIn($scope, self::RUN_KEY, $runToken, $ttl);
        });
    }

    private function charge(User $user, string $runToken, int $reservation): void
    {
        $scope = $this->state->userScope((int) $user->getKey());
        $chargeKey = $this->chargeKey($runToken);
        $limit = $this->dailyLimit();
        $dayKey = $this->dayKey();

        // Every credential is charged, re-mints of one run included: each opens its own
        // live session on the service, which no revoke reaches.
        $this->state->exclusivelyIn($scope, $dayKey, function () use ($scope, $chargeKey, $reservation, $limit, $dayKey): void {
            $spent = (int) $this->state->getIn($scope, $dayKey);

            if ($spent + $reservation > $limit) {
                throw new SpeechRefused('speech_daily_limit', 429, $this->secondsLeftToday());
            }

            $this->state->putIn($scope, $dayKey, $spent + $reservation, $this->secondsLeftToday());
            $this->state->putIn($scope, $chargeKey, $reservation, ReadingProbeSession::MAX_ELAPSED_SECONDS);
        });
    }

    /**
     * @return array{token: string, expires_at: int}
     */
    private function issue(int $ttl): array
    {
        $key = trim((string) config('speech.key'));
        $url = trim((string) config('speech.mint_url'));

        if ($key === '' || $url === '') {
            throw new SpeechRefused('speech_unavailable', 503);
        }

        try {
            $response = Http::withToken($key)
                ->acceptJson()
                ->connectTimeout(max(1, (int) ceil($this->timeout())))
                ->timeout($this->timeout())
                ->post($url, ['scopes' => ['stt', 'tts'], 'ttl' => $ttl]);
        } catch (Throwable $exception) {
            Log::warning('speech.token.mint_failed', ['reason' => class_basename($exception)]);

            throw new SpeechRefused('speech_unavailable', 503);
        }

        $token = (string) $response->json('token', '');
        $expiresAt = (int) $response->json('expires_at', 0);

        if (! $response->successful() || $token === '' || $expiresAt <= 0) {
            Log::warning('speech.token.mint_refused', ['status' => $response->status()]);

            throw new SpeechRefused('speech_unavailable', 503);
        }

        return ['token' => $token, 'expires_at' => $expiresAt];
    }

    private function chargeKey(string $runToken): string
    {
        return 'speech:charged:'.hash('sha256', $runToken);
    }

    private function dayKey(): string
    {
        return 'speech:day:'.now()->toDateString();
    }

    private function dailyLimit(): int
    {
        return max(0, (int) config('speech.daily_seconds_per_reader'));
    }

    private function reservation(int $duration): int
    {
        return ReadingProbeSession::duration($duration);
    }

    private function ttl(int $reserved): int
    {
        return min(max(60, (int) config('speech.token_ttl_seconds')), $reserved + self::TOKEN_MARGIN_SECONDS);
    }

    private function timeout(): float
    {
        return max(0.2, ((int) config('speech.mint_timeout_ms')) / 1000);
    }

    private function secondsLeftToday(): int
    {
        return max(60, now()->endOfDay()->getTimestamp() - now()->getTimestamp() + 1);
    }
}
