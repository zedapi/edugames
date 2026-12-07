<?php

namespace App\Services\Games;

use App\Models\ContentSet;
use App\Services\Analytics\DailyAnalyticsService;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Facades\Cache;

class TugOfWarRoundService
{
    public const ROUND_TTL_SECONDS = 7200;

    private const SUBMIT_COOLDOWN_SECONDS = 2;

    private const TRACKED_ROUNDS = 4;

    private const CONSUMED_MARKER_TTL_SECONDS = 86400;

    public function __construct(
        private readonly GamePlayStatsService $stats,
        private readonly DailyAnalyticsService $analytics,
        private readonly GameSessionState $state,
        private readonly GuestRoundQuota $quota,
    ) {}

    public function playTokenForContentSet(ContentSet $contentSet, Session $session): string
    {
        return $this->playToken($this->contentSetSourceKey($contentSet), $session);
    }

    public function playTokenForDemo(string $slug, Session $session): string
    {
        return $this->playToken($this->demoSourceKey($slug), $session);
    }

    public function resultViewer(?Authenticatable $user): string
    {
        return $this->resultViewerFor($user, (string) config('app.key'));
    }

    /**
     * @return list<string>
     */
    public function previousResultViewers(?Authenticatable $user): array
    {
        $keys = array_filter((array) config('app.previous_keys', []), fn (mixed $key): bool => is_string($key) && $key !== '');

        return array_values(array_map(fn (string $key): string => $this->resultViewerFor($user, $key), $keys));
    }

    private function resultViewerFor(?Authenticatable $user, string $key): string
    {
        $userId = (int) ($user?->getAuthIdentifier() ?: 0);
        $subject = $userId > 0 ? 'user:'.$userId : 'guest';

        return substr(hash_hmac('sha256', 'tug-of-war-result-viewer|'.$subject, $key), 0, 32);
    }

    /**
     * @return array{ok:bool,round_token:string,play_token:string}
     */
    public function startContentSetRound(
        ContentSet $contentSet,
        string $gameKey,
        ?Authenticatable $user,
        Session $session,
        string $playToken,
        string $userAgent,
    ): array {
        return $this->startRound(
            sourceKey: $this->contentSetSourceKey($contentSet),
            analyticsContext: $gameKey,
            user: $user,
            session: $session,
            playToken: $playToken,
            userAgent: $userAgent,
        );
    }

    /**
     * @return array{ok:bool,round_token:string,play_token:string}
     */
    public function startDemoRound(
        string $slug,
        string $gameKey,
        ?Authenticatable $user,
        Session $session,
        string $playToken,
        string $userAgent,
    ): array {
        return $this->startRound(
            sourceKey: $this->demoSourceKey($slug),
            analyticsContext: $gameKey.':demo',
            user: $user,
            session: $session,
            playToken: $playToken,
            userAgent: $userAgent,
        );
    }

    /**
     * @return array{ok:bool,counted:bool,play_token:string}
     */
    public function completeContentSetRound(
        ContentSet $contentSet,
        string $gameKey,
        ?Authenticatable $user,
        Session $session,
        array $payload,
        string $userAgent,
    ): array {
        $counted = $this->completeRound(
            sourceKey: $this->contentSetSourceKey($contentSet),
            analyticsContext: $gameKey,
            user: $user,
            session: $session,
            payload: $payload,
            userAgent: $userAgent,
            recordPlay: fn (): bool => $this->stats->tryRecordPlay($contentSet, $gameKey),
        );

        return [
            'ok' => true,
            'counted' => $counted,
            'play_token' => $this->playToken($this->contentSetSourceKey($contentSet), $session),
        ];
    }

    /**
     * @return array{ok:bool,counted:bool,play_token:string}
     */
    public function completeDemoRound(
        string $slug,
        string $gameKey,
        ?Authenticatable $user,
        Session $session,
        array $payload,
        string $userAgent,
    ): array {
        $counted = $this->completeRound(
            sourceKey: $this->demoSourceKey($slug),
            analyticsContext: $gameKey.':demo',
            user: $user,
            session: $session,
            payload: $payload,
            userAgent: $userAgent,
            recordPlay: fn (): bool => $this->stats->tryRecordDemoPlay($slug, $gameKey),
        );

        return [
            'ok' => true,
            'counted' => $counted,
            'play_token' => $this->playToken($this->demoSourceKey($slug), $session),
        ];
    }

    private function playToken(string $sourceKey, Session $session): string
    {
        $token = trim((string) $this->state->get($session, $this->playTokenStateKey($sourceKey)));

        if ($token === '') {
            return $this->rotatePlayToken($sourceKey, $session);
        }

        $this->state->put($session, $this->playTokenStateKey($sourceKey), $token, $this->state->sessionLifetimeSeconds());

        return $token;
    }

    /**
     * @return array{ok:bool,round_token:string,play_token:string}
     */
    private function startRound(
        string $sourceKey,
        string $analyticsContext,
        ?Authenticatable $user,
        Session $session,
        string $playToken,
        string $userAgent,
    ): array {
        $this->assertValidPlayToken($sourceKey, $playToken, $session);

        // After the token check and before the round exists: a forged token must not cost
        // a guest a round, and a refused round must not be counted as started. The unit is
        // not spent here: the state lock below can still abort with 429, the client reads
        // that as a cooldown and posts again until the round TTL, so spending before it
        // costs a guest the whole day's allowance for a round that never started.
        $gate = $this->quota->enforce($user, request(), GuestRoundQuota::SHAPE_OK, spend: false);

        $roundToken = bin2hex(random_bytes(20));
        $scope = $this->state->scope($session);
        $key = $this->roundStateKey($sourceKey);
        $round = [
            'token' => $roundToken,
            'issued_at' => now()->getTimestamp(),
            'user_agent_hash' => sha1($this->normalizeUserAgent($userAgent)),
            'user_id' => (int) ($user?->getAuthIdentifier() ?: 0),
            'consumed_at' => 0,
        ];

        $this->state->exclusivelyIn($scope, $key, function () use ($scope, $key, $round): void {
            $this->storeTrackedRounds($scope, $key, [$round, ...$this->trackedRounds($this->state->getIn($scope, $key))]);
        });

        $this->quota->spend($user, request());

        if ($round['user_id'] > 0) {
            $this->rememberRoundScope($round['user_id'], $sourceKey, $scope);
        }

        $this->analytics->recordUserEvent(
            DailyAnalyticsService::EVENT_GAMEPLAY_START,
            $user,
            $analyticsContext,
        );

        return array_filter([
            'ok' => true,
            'round_token' => $roundToken,
            'play_token' => $this->playToken($sourceKey, $session),
            'guest_gate' => $gate,
        ], static fn (mixed $value): bool => $value !== null);
    }

    private function completeRound(
        string $sourceKey,
        string $analyticsContext,
        ?Authenticatable $user,
        Session $session,
        array $payload,
        string $userAgent,
        callable $recordPlay,
    ): bool {
        $this->assertValidPlayToken($sourceKey, (string) ($payload['play_token'] ?? ''), $session);
        $this->assertWinner((string) ($payload['winner'] ?? ''));
        $this->assertReason((string) ($payload['reason'] ?? ''));

        $round = $this->consumeRoundState(
            $sourceKey,
            (string) ($payload['round_token'] ?? ''),
            max(0, (int) ($payload['elapsed_ms'] ?? 0)),
            $user,
            $session,
            $userAgent,
            function () use ($recordPlay, $user, $analyticsContext): void {
                if (! $recordPlay()) {
                    abort(response()->json(['ok' => false, 'error' => 'Play not recorded'], 503));
                }

                $this->analytics->recordUserEvent(
                    DailyAnalyticsService::EVENT_GAMEPLAY_SUBMIT,
                    $user,
                    $analyticsContext,
                );
            },
        );

        return $round['consumed_at'] === 0;
    }

    private function rememberRoundScope(int $userId, string $sourceKey, string $scope): void
    {
        $userScope = $this->state->userScope($userId);
        $key = $this->roundScopesStateKey($sourceKey);

        $this->state->exclusivelyIn($userScope, $key, function () use ($userScope, $key, $scope): void {
            $scopes = array_values(array_unique([$scope, ...$this->rememberedRoundScopes($this->state->getIn($userScope, $key))]));

            $this->state->putIn($userScope, $key, array_slice($scopes, 0, self::TRACKED_ROUNDS), self::ROUND_TTL_SECONDS);
        });
    }

    /**
     * @return list<string>
     */
    private function rememberedRoundScopes(mixed $value): array
    {
        return array_values(array_filter(is_array($value) ? $value : [], fn (mixed $scope): bool => is_string($scope) && $scope !== ''));
    }

    private function assertValidPlayToken(string $sourceKey, string $incoming, Session $session): void
    {
        $expected = (string) $this->state->get($session, $this->playTokenStateKey($sourceKey));

        if ($incoming === '' || $expected === '' || ! hash_equals($expected, $incoming)) {
            abort(response()->json(['ok' => false, 'error' => 'Invalid play token'], 403));
        }
    }

    private function assertWinner(string $winner): void
    {
        if (! in_array($winner, ['left', 'right'], true)) {
            abort(response()->json(['ok' => false, 'error' => 'Winner is required'], 422));
        }
    }

    private function assertReason(string $reason): void
    {
        if (! in_array($reason, ['rope', 'score', 'time'], true)) {
            abort(response()->json(['ok' => false, 'error' => 'Invalid round reason'], 422));
        }
    }

    /**
     * @param  array{issued_at:int}  $round
     */
    private function assertPlausibleElapsed(array $round, int $elapsedMs): void
    {
        $serverElapsedMs = max(0, (now()->getTimestamp() - $round['issued_at']) * 1000);

        if ($elapsedMs > 0 && $elapsedMs > ($serverElapsedMs + 60000)) {
            abort(response()->json(['ok' => false, 'error' => 'Invalid elapsed time'], 422));
        }
    }

    private function assertSubmitCooldown(string $sourceKey, string $scope): void
    {
        $lastSubmit = (int) $this->state->getIn($scope, $this->lastSubmitStateKey($sourceKey));

        if ($lastSubmit > 0 && (now()->getTimestamp() - $lastSubmit) < self::SUBMIT_COOLDOWN_SECONDS) {
            abort(response()->json(['ok' => false, 'error' => 'Too many requests'], 429));
        }
    }

    /**
     * @param  callable(): void  $count
     * @return array{token:string,issued_at:int,user_agent_hash:string,user_id:int,consumed_at:int}
     */
    private function consumeRoundState(
        string $sourceKey,
        string $roundToken,
        int $elapsedMs,
        ?Authenticatable $user,
        Session $session,
        string $userAgent,
        callable $count,
    ): array {
        $key = $this->roundStateKey($sourceKey);
        $userId = (int) ($user?->getAuthIdentifier() ?: 0);
        $userAgentHash = sha1($this->normalizeUserAgent($userAgent));
        $current = $this->state->scope($session);
        $scopes = [$current];

        if ($userId > 0) {
            $remembered = $this->rememberedRoundScopes($this->state->getIn($this->state->userScope($userId), $this->roundScopesStateKey($sourceKey)));
            $scopes = array_values(array_unique([$current, ...$remembered]));
        }

        $currentHasRounds = false;

        foreach ($scopes as $scope) {
            $state = $this->state->exclusivelyIn($scope, $key, function () use ($scope, $key, $sourceKey, $roundToken, $elapsedMs, $userId, $userAgentHash, $count): array|bool|null {
                $rounds = $this->trackedRounds($this->state->getIn($scope, $key));

                if ($rounds === []) {
                    return null;
                }

                foreach ($rounds as $index => $round) {
                    if ($roundToken === '' || ! hash_equals($round['token'], $roundToken)) {
                        continue;
                    }

                    if ($round['user_id'] !== $userId || ! hash_equals($round['user_agent_hash'], $userAgentHash)) {
                        return false;
                    }

                    if ($round['consumed_at'] > 0) {
                        return $round;
                    }

                    $this->assertSubmitCooldown($sourceKey, $scope);
                    $this->assertPlausibleElapsed($round, $elapsedMs);

                    $count();

                    $rounds[$index]['consumed_at'] = now()->getTimestamp();
                    Cache::put($this->consumedMarkerKey($round['token']), true, now()->addSeconds(self::CONSUMED_MARKER_TTL_SECONDS));
                    $this->storeTrackedRounds($scope, $key, $rounds);
                    $this->state->putIn($scope, $this->lastSubmitStateKey($sourceKey), now()->getTimestamp(), self::SUBMIT_COOLDOWN_SECONDS + 1);

                    return $round;
                }

                return true;
            });

            if ($scope === $current) {
                $currentHasRounds = $state !== null;
            }

            if (is_array($state)) {
                return $state;
            }

            if ($this->wasCounted($roundToken)) {
                return $this->countedReplay($roundToken);
            }

            if ($state === false) {
                abort(response()->json(['ok' => false, 'error' => 'Invalid round token'], 409));
            }
        }

        abort(response()->json([
            'ok' => false,
            'error' => $currentHasRounds ? 'Invalid round token' : 'Round not started',
        ], 409));
    }

    private function wasCounted(string $roundToken): bool
    {
        return $roundToken !== '' && Cache::has($this->consumedMarkerKey($roundToken));
    }

    /**
     * @return array{token:string,issued_at:int,user_agent_hash:string,user_id:int,consumed_at:int}
     */
    private function countedReplay(string $roundToken): array
    {
        return ['token' => $roundToken, 'issued_at' => 0, 'user_agent_hash' => '', 'user_id' => 0, 'consumed_at' => 1];
    }

    private function consumedMarkerKey(string $roundToken): string
    {
        return 'games:tug-of-war:consumed:'.hash('sha256', $roundToken);
    }

    /**
     * @return list<array{token:string,issued_at:int,user_agent_hash:string,user_id:int,consumed_at:int}>
     */
    private function trackedRounds(mixed $state): array
    {
        if (! is_array($state)) {
            return [];
        }

        $entries = isset($state['token']) ? [$state] : [];

        foreach ((array) ($state['previous'] ?? []) as $entry) {
            if (is_array($entry)) {
                $entries[] = $entry;
            }
        }

        $now = now()->getTimestamp();
        $rounds = [];

        foreach ($entries as $entry) {
            $round = [
                'token' => trim((string) ($entry['token'] ?? '')),
                'issued_at' => (int) ($entry['issued_at'] ?? 0),
                'user_agent_hash' => (string) ($entry['user_agent_hash'] ?? ''),
                'user_id' => (int) ($entry['user_id'] ?? 0),
                'consumed_at' => (int) ($entry['consumed_at'] ?? 0),
            ];

            if ($round['token'] !== '' && $round['issued_at'] > 0 && ($now - $round['issued_at']) <= self::ROUND_TTL_SECONDS) {
                $rounds[] = $round;
            }
        }

        usort($rounds, fn (array $a, array $b): int => $b['issued_at'] <=> $a['issued_at']);

        return array_slice($rounds, 0, self::TRACKED_ROUNDS);
    }

    /**
     * @param  list<array{token:string,issued_at:int,user_agent_hash:string,user_id:int,consumed_at:int}>  $rounds
     */
    private function storeTrackedRounds(string $scope, string $key, array $rounds): void
    {
        $rounds = $this->trackedRounds(['previous' => $rounds]);

        if ($rounds === []) {
            $this->state->forgetIn($scope, $key);

            return;
        }

        $latest = $rounds[0]['consumed_at'] === 0 ? array_shift($rounds) : [];
        unset($latest['consumed_at']);

        $this->state->putIn($scope, $key, [...$latest, 'previous' => $rounds], self::ROUND_TTL_SECONDS);
    }

    private function rotatePlayToken(string $sourceKey, Session $session): string
    {
        $token = bin2hex(random_bytes(20));
        $this->state->put($session, $this->playTokenStateKey($sourceKey), $token, $this->state->sessionLifetimeSeconds());

        return $token;
    }

    private function normalizeUserAgent(string $userAgent): string
    {
        return trim(strtolower($userAgent));
    }

    private function contentSetSourceKey(ContentSet $contentSet): string
    {
        return 'set:'.(int) $contentSet->getKey();
    }

    private function demoSourceKey(string $slug): string
    {
        return 'demo:'.trim($slug);
    }

    private function playTokenStateKey(string $sourceKey): string
    {
        return sprintf('tug-of-war:%s:play-token', sha1($sourceKey));
    }

    private function roundScopesStateKey(string $sourceKey): string
    {
        return sprintf('tug-of-war:%s:round-scopes', sha1($sourceKey));
    }

    private function roundStateKey(string $sourceKey): string
    {
        return sprintf('tug-of-war:%s:round', sha1($sourceKey));
    }

    private function lastSubmitStateKey(string $sourceKey): string
    {
        return sprintf('tug-of-war:%s:last-submit', sha1($sourceKey));
    }
}
