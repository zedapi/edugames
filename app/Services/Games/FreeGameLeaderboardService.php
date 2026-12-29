<?php

namespace App\Services\Games;

use App\Http\Middleware\RecordVisitorAnalytics;
use App\Models\FreeGameRanking;
use App\Models\User;
use App\Services\Analytics\DailyAnalyticsService;
use App\Support\GuestBinding;
use App\Support\UserPublicId;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Contracts\Session\Session;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Redis;
use Normalizer;

class FreeGameLeaderboardService
{
    private const LEADERBOARD_LIMIT = 10;

    public const RATINGS_DEPTH = 50;

    private const TOP_RANKINGS_CACHE_SECONDS = 60;

    private const ROUND_TTL_SECONDS = 7200;

    private const PLAY_TOKEN_TTL_SECONDS = self::ROUND_TTL_SECONDS * 2;

    private const SUBMIT_COOLDOWN_SECONDS = 2;

    private const MAX_PROGRESS_UPDATES = 2000;

    private const TRACKED_ROUNDS = 4;

    private const SUBMITTED_RESULT_TTL_SECONDS = 600;

    /**
     * The mental-arithmetic chips the UI actually offers. A value outside these
     * lists is a forged scoring basis, not a generous input, so the round refuses
     * to start rather than the submit refusing to save.
     */
    private const MA_CHAIN_PRESETS = [2, 3, 4, 5, 7, 10, 15, 20];

    private const MA_EXAMPLE_PRESETS = [5, 10, 15, 20, 30, 40];

    private const MA_PAUSE_PRESETS = [500, 1000, 1500, 2000, 3000, 4000];

    /**
     * Fastest sustainable scoring rate per game, in score points per second, with
     * headroom over the per-answer floors the submit validators already enforce.
     * The control exists to make a forged maximum score impossible, not to police
     * skilled play.
     */
    private const PROGRESS_RATE_PER_SECOND = [
        'colors' => 20.0,
        'flags' => 4.0,
        'memory' => 20.0,
        'mental-arithmetic' => 120.0,
    ];

    private ?array $badWordsCache = null;

    public const TEXT_FIELD_RULES = [
        'play_token' => ['nullable', 'string'],
        'username' => ['nullable', 'string'],
        'round_token' => ['nullable', 'string'],
        'result_token' => ['nullable', 'string'],
    ];

    public function __construct(
        private readonly DailyAnalyticsService $analytics,
        private readonly GameSessionState $state,
        private readonly GuestRoundQuota $quota,
        private readonly GameHubCacheService $hubCache,
    ) {}

    public function config(string $slug): array
    {
        $config = (array) config('games.free_games.'.$slug, []);

        if ($config === []) {
            abort(404);
        }

        return [
            'slug' => $slug,
            ...$config,
        ];
    }

    public function playToken(string $slug, Session $session): string
    {
        $token = $this->storedPlayToken($slug, $session)['token'];

        if ($token === '' || strlen($token) < 16 || ! $this->playTokenIsFresh($slug, $session)) {
            return $this->rotatePlayToken($slug, $session);
        }

        return $token;
    }

    private function rotatePlayToken(string $slug, Session $session): string
    {
        $token = bin2hex(random_bytes(16));
        $this->state->put($session, $this->playTokenStateKey($slug), [
            'token' => $token,
            'issued_at' => now()->getTimestamp(),
        ], self::PLAY_TOKEN_TTL_SECONDS);

        return $token;
    }

    public function leaderboard(string $slug): array
    {
        $items = $this->readLeaderboardFromRedis($slug);

        if ($items !== []) {
            return $this->withRanks($items);
        }

        return $this->withRanks($this->rebuildLeaderboardFromDatabase($slug));
    }

    public function snapshot(string $slug, ?User $user, ?string $username = null, ?Session $session = null): array
    {
        return [
            'rankings' => $this->leaderboard($slug),
            'personal_best' => $this->personalBest($slug, $user, $username, $session),
        ];
    }

    public function topRankings(string $slug, int $limit, ?User $user = null, ?string $username = null, ?Session $session = null): array
    {
        $limit = min(max(1, $limit), self::RATINGS_DEPTH);
        $cacheKey = $this->topRankingsCacheKey($slug, $limit);

        $rows = $this->cachedTopRows($cacheKey);

        if ($rows === null) {
            $rows = $this->rebuildTopRows($slug, $limit, $cacheKey);
        }

        $personalBest = $this->personalBest($slug, $user, $username, $session);
        $ownKey = $rows === null ? null : $this->ownIdentityKey($user, $username, $session);

        return [
            'rows' => array_map(
                static fn (array $row): array => [
                    'username' => $row['username'],
                    'level' => $row['level'],
                    'score' => $row['score'],
                    'time' => $row['time'],
                    'rank' => $row['rank'],
                    'own' => $ownKey !== null && ($row['identity_key'] ?? null) === $ownKey,
                ],
                $rows ?? [],
            ),
            'failed' => $rows === null,
            'personal_best' => $personalBest,
        ];
    }

    private function topRankingsCacheKey(string $slug, int $limit): string
    {
        return sprintf('free-games:%s:top:%d', $slug, $limit);
    }

    private function cachedTopRows(string $cacheKey): ?array
    {
        try {
            $cached = Cache::get($cacheKey);

            return is_array($cached) ? $cached : null;
        } catch (\Throwable) {
            return null;
        }
    }

    private function rebuildTopRows(string $slug, int $limit, string $cacheKey): ?array
    {
        try {
            $lock = Cache::lock($cacheKey.':lock', 10);
        } catch (\Throwable) {
            return $this->queryTopRows($slug, $limit, $cacheKey);
        }

        try {
            if (! $lock->get()) {
                return $this->cachedTopRows($cacheKey.':stale') ?? $this->queryTopRows($slug, $limit, $cacheKey);
            }
        } catch (\Throwable) {
            return $this->queryTopRows($slug, $limit, $cacheKey);
        }

        try {
            return $this->cachedTopRows($cacheKey) ?? $this->queryTopRows($slug, $limit, $cacheKey);
        } finally {
            try {
                $lock->release();
            } catch (\Throwable) {
                // The lock expires on its own.
            }
        }
    }

    private function queryTopRows(string $slug, int $limit, string $cacheKey): ?array
    {
        try {
            $rows = $this->withRanks(
                FreeGameRanking::query()
                    ->select(['username', 'level', 'score', 'duration_seconds', 'identity_key'])
                    ->where('game_slug', $slug)
                    ->whereNotExists(fn (Builder $query): Builder => $query->selectRaw('1')
                        ->from('users')
                        ->whereColumn('users.id', 'free_game_rankings.user_id')
                        ->whereNotNull('users.deleted_at'))
                    ->orderByDesc('score')
                    ->orderBy('duration_seconds')
                    ->orderBy('updated_at')
                    ->limit($limit)
                    ->get()
                    ->map(fn (FreeGameRanking $row): array => [
                        'username' => (string) $row->username,
                        'level' => (int) $row->level,
                        'score' => (int) $row->score,
                        'time' => (int) $row->duration_seconds,
                        'identity_key' => (string) $row->identity_key,
                    ])
                    ->all(),
            );
        } catch (\Throwable $exception) {
            Log::warning('Free game ratings read failed', [
                'slug' => $slug,
                'exception' => $exception::class,
            ]);

            return null;
        }

        try {
            Cache::put($cacheKey, $rows, self::TOP_RANKINGS_CACHE_SECONDS);
            Cache::put($cacheKey.':stale', $rows, self::TOP_RANKINGS_CACHE_SECONDS * 10);
        } catch (\Throwable) {
            // A missed write only costs another query.
        }

        return $rows;
    }

    private function ownIdentityKey(?User $user, ?string $username, ?Session $session): ?string
    {
        $resolved = $this->resolveUsername($user, (string) $username);

        if ($resolved === '') {
            return null;
        }

        if ($user) {
            return $this->identityKey($user, $resolved, $session);
        }

        $bindingHash = $session === null ? null : GuestBinding::existingHash($session);

        return $bindingHash === null ? null : $this->guestIdentityKey($resolved, $bindingHash);
    }

    public function startRound(
        string $slug,
        ?User $user,
        array $payload,
        string $ip,
        string $userAgent,
        Session $session,
    ): array {
        $this->assertValidPlayToken($slug, (string) ($payload['play_token'] ?? ''), $session);

        $username = $this->resolveUsername($user, (string) ($payload['username'] ?? ''));

        $this->assertUsernameIsValid($username);

        // The scoring basis is fixed here, before the first example is drawn.
        // Reading it from the submit payload instead would let a client that
        // never rendered a round choose the multipliers its own score is
        // recomputed from.
        $settings = $slug === 'mental-arithmetic'
            ? $this->normalizeMentalArithmeticSettings($payload['settings'] ?? null)
            : null;

        $level = $settings !== null
            ? $this->mentalArithmeticTier($settings)
            : $this->roundLevel($slug, (int) ($payload['level'] ?? 0));

        // After the token check and after every check that can still answer 422, so a
        // request that never reaches a round spends nothing.
        $gate = $this->quota->enforce($user, request(), GuestRoundQuota::SHAPE_OK);

        $roundToken = bin2hex(random_bytes(20));
        $this->storeRoundState($this->roundTokenCacheKey($slug, $roundToken), [
            'identity_key' => $this->identityKey($user, $username, $session),
            'issued_at' => microtime(true),
            'level' => $level,
            'settings' => $settings,
            'session_binding_hash' => $this->sessionBindingHash($session),
            'user_agent_hash' => sha1($this->normalizeUserAgent($userAgent)),
            'user_id' => $user?->getKey(),
            'username' => $username,
            'progress_score' => 0,
            'progress_updates' => 0,
            'progress_at' => microtime(true),
        ], self::ROUND_TTL_SECONDS);

        $this->trackRound($slug, $session, $roundToken);

        return array_filter([
            'ok' => true,
            'play_token' => $this->playToken($slug, $session),
            'round_token' => $roundToken,
            'username' => $username,
            'level' => $level,
            'guest_gate' => $gate,
        ], static fn (mixed $value): bool => $value !== null);
    }

    /**
     * Server-side progress ledger. A round may only ever claim a score the server
     * already watched being earned, one bounded step at a time, so a single forged
     * submit can no longer mint a top result.
     */
    public function recordProgress(
        string $slug,
        ?User $user,
        array $payload,
        string $ip,
        Session $session,
        string $userAgent = '',
    ): array {
        $roundToken = trim((string) ($payload['round_token'] ?? ''));

        // Read, check and write one round's ledger as a unit: two overlapping updates would
        // otherwise both read the same score and the later write could lower it (ARCH-08).
        return $this->exclusivelyForRound(
            $slug,
            $roundToken,
            'Too many progress updates',
            fn (): array => $this->applyProgress($slug, $user, $payload, $session, $userAgent, $roundToken),
        );
    }

    /**
     * @template TResult
     *
     * @param  callable(): TResult  $callback
     * @return TResult
     */
    private function exclusivelyForRound(string $slug, string $roundToken, string $busyError, callable $callback): mixed
    {
        try {
            return cache()->lock($this->roundTokenCacheKey($slug, $roundToken).':progress', 5)->block(3, $callback);
        } catch (LockTimeoutException) {
            abort(response()->json(['ok' => false, 'error' => $busyError], 429));
        }
    }

    private function applyProgress(
        string $slug,
        ?User $user,
        array $payload,
        Session $session,
        string $userAgent,
        string $roundToken,
    ): array {
        $round = $this->validateRoundToken($slug, $roundToken, $user, $userAgent, $session);

        $claimed = max(0, (int) ($payload['score'] ?? 0));
        $recorded = max(0, (int) ($round['progress_score'] ?? 0));
        $updates = max(0, (int) ($round['progress_updates'] ?? 0)) + 1;

        if ($updates > self::MAX_PROGRESS_UPDATES) {
            abort(response()->json(['ok' => false, 'error' => 'Too many progress updates'], 429));
        }

        if ($claimed < $recorded) {
            abort(response()->json(['ok' => false, 'error' => 'Progress cannot decrease'], 422));
        }

        $elapsed = max(0.0, microtime(true) - (float) ($round['issued_at'] ?? microtime(true)));
        $ceiling = $this->progressCeiling($slug, $elapsed, $round);

        if ($claimed > $ceiling) {
            abort(response()->json(['ok' => false, 'error' => 'Progress is faster than the game allows'], 422));
        }

        $this->storeRoundState($this->roundTokenCacheKey($slug, $roundToken), [
            ...$round,
            'progress_score' => $claimed,
            'progress_updates' => $updates,
            'progress_at' => microtime(true),
        ], self::ROUND_TTL_SECONDS);

        return ['ok' => true, 'progress' => $claimed];
    }

    public function submit(
        string $slug,
        ?User $user,
        array $payload,
        string $ip,
        Session $session,
        string $userAgent = '',
    ): array {
        $this->assertValidPlayToken($slug, (string) ($payload['play_token'] ?? ''), $session);
        $roundToken = trim((string) ($payload['round_token'] ?? ''));
        $resultToken = trim((string) ($payload['result_token'] ?? ''));

        return $this->exclusivelyForRound(
            $slug,
            $roundToken,
            'Too many requests',
            fn (): array => $this->settleRound($slug, $user, $payload, $ip, $session, $userAgent, $roundToken, $resultToken),
        );
    }

    private function settleRound(
        string $slug,
        ?User $user,
        array $payload,
        string $ip,
        Session $session,
        string $userAgent,
        string $roundToken,
        string $resultToken,
    ): array {
        if ($this->isSubmittedResult($slug, $roundToken, $resultToken)) {
            return [
                'ok' => true,
                'cached' => true,
                'duplicate' => true,
                'updated' => false,
                ...$this->snapshot($slug, $user, $this->resolveUsername($user, (string) ($payload['username'] ?? '')), $session),
                'play_token' => $this->playToken($slug, $session),
            ];
        }

        [$score, $level, $duration, $username, $identityKey, $resultToken] = $this->validateSubmission($slug, $user, $payload, $session, $userAgent, $roundToken);

        $this->consumeResultToken($slug, $resultToken);

        try {
            $result = $this->storeResult($slug, $user, $ip, $session, $score, $level, $duration, $username, $identityKey);
            $this->rememberSubmittedResult($slug, $roundToken, $resultToken);
        } catch (\Throwable $exception) {
            $this->forgetOnce($this->resultTokenKey($slug, $resultToken));

            throw $exception;
        }

        if (! ($result['duplicate'] ?? false)) {
            $this->analytics->recordUserEvent(DailyAnalyticsService::EVENT_GAMEPLAY_SUBMIT, $user, $slug);
        }

        $this->forgetRound($slug, $session, $roundToken);

        return $result;
    }

    private function storeResult(
        string $slug,
        ?User $user,
        string $ip,
        Session $session,
        int $score,
        int $level,
        int $duration,
        string $username,
        string $identityKey,
    ): array {
        $idempotencyKey = sprintf(
            'free-games:%s:idemp:%s',
            $slug,
            sha1(implode('|', [$identityKey, $level, $score, $duration, $ip])),
        );

        if (! $this->rememberOnce($idempotencyKey, 180)) {
            $existingBest = $this->bestScore($slug, $identityKey);

            if ($existingBest) {
                return [
                    'ok' => true,
                    'cached' => true,
                    'duplicate' => true,
                    'updated' => false,
                    ...$this->snapshot($slug, $user, $username, $session),
                    'play_token' => $this->playToken($slug, $session),
                ];
            }
        }

        try {
            return $this->persistResult($slug, $user, $session, $score, $level, $duration, $username, $identityKey);
        } catch (\Throwable $exception) {
            $this->forgetOnce($idempotencyKey);

            throw $exception;
        }
    }

    private function persistResult(
        string $slug,
        ?User $user,
        Session $session,
        int $score,
        int $level,
        int $duration,
        string $username,
        string $identityKey,
    ): array {

        $best = $this->bestScore($slug, $identityKey);
        if ($best && ! $this->isBetter($score, $duration, $best['score'], $best['duration'])) {
            return [
                'ok' => true,
                'cached' => true,
                'skipped' => true,
                'updated' => false,
                ...$this->snapshot($slug, $user, $username, $session),
                'play_token' => $this->playToken($slug, $session),
            ];
        }

        [$ranking, $updated] = DB::transaction(function () use ($slug, $identityKey, $user, $username, $level, $score, $duration): array {
            $existing = FreeGameRanking::query()
                ->where('game_slug', $slug)
                ->where('identity_key', $identityKey)
                ->lockForUpdate()
                ->first();

            if ($existing && ! $this->isBetter($score, $duration, (int) $existing->score, (int) $existing->duration_seconds)) {
                return [$existing, false];
            }

            $ranking = FreeGameRanking::query()->updateOrCreate(
                [
                    'game_slug' => $slug,
                    'identity_key' => $identityKey,
                ],
                [
                    'user_id' => $user?->getKey(),
                    'username' => $username,
                    'level' => $level,
                    'score' => $score,
                    'duration_seconds' => $duration,
                ],
            );

            return [$ranking, true];
        });

        if (! $updated) {
            return [
                'ok' => true,
                'cached' => true,
                'skipped' => true,
                'updated' => false,
                ...$this->snapshot($slug, $user, $username, $session),
                'play_token' => $this->playToken($slug, $session),
            ];
        }

        $this->writeLeaderboardEntry($slug, $identityKey, [
            'username' => $ranking->username,
            'level' => (int) $ranking->level,
            'score' => (int) $ranking->score,
            'time' => (int) $ranking->duration_seconds,
        ]);

        $this->state->put($session, $this->lastSubmitStateKey($slug), now()->getTimestamp(), self::SUBMIT_COOLDOWN_SECONDS + 1);

        return [
            'ok' => true,
            'updated' => true,
            ...$this->snapshot($slug, $user, $username, $session),
            'play_token' => $this->playToken($slug, $session),
        ];
    }

    /**
     * The score it is given was produced by this application's own grader, one answer at a time, so the round token and the per-game score validators, which exist to make a client-claimed score forgery-resistant, have nothing left to protect here. progressCeiling() and assertProgressCoversScore() are not forgery guards: they bound a score against the wall clock, and skipping validateSubmission() drops that bound, so the caller must apply its own floor before calling this method, and a future caller that passes a client-supplied score, or calls it without that floor, defeats both halves.
     *
     * @return array<string, mixed>
     */
    public function recordServerScoredResult(
        string $slug,
        ?User $user,
        string $username,
        int $level,
        int $score,
        int $duration,
        Session $session,
    ): array {
        $username = $this->resolveUsername($user, $username);
        $identityKey = $this->identityKey($user, $username, $session);
        $this->assertSubmitCooldown($slug, $session);
        $this->assertUsernameIsValid($username);

        return $this->persistResult($slug, $user, $session, $score, $level, $duration, $username, $identityKey);
    }

    public function analytics(string $slug): void
    {
        $this->config($slug);

        if (RecordVisitorAnalytics::isBotAgent(request()->userAgent())) {
            return;
        }

        $this->analytics->recordGamePlay(DailyAnalyticsService::CONTEXT_FREE_GAME, $slug);
    }

    public function badWordsPayload(): array
    {
        if (is_array($this->badWordsCache)) {
            return $this->badWordsCache;
        }

        $path = resource_path('data/bad_words.json');

        if (! File::exists($path)) {
            return $this->badWordsCache = [];
        }

        $decoded = json_decode((string) File::get($path), true);

        return $this->badWordsCache = is_array($decoded) ? $decoded : [];
    }

    public function assertPlayToken(string $slug, string $incoming, Session $session): void
    {
        $this->assertValidPlayToken($slug, $incoming, $session);
    }

    private function assertValidPlayToken(string $slug, string $incoming, Session $session): void
    {
        $expected = $this->storedPlayToken($slug, $session)['token'];

        if ($incoming === '' || $expected === '' || ! hash_equals($expected, $incoming)) {
            abort(response()->json(['ok' => false, 'error' => 'Invalid play token'], 403));
        }

        // The mint timestamp was written and never read, so a token from a tab
        // left open overnight stayed valid indefinitely. A stale token now fails
        // and the page reload mints a fresh one.
        if (! $this->playTokenIsFresh($slug, $session)) {
            abort(response()->json(['ok' => false, 'error' => 'Play token expired'], 403));
        }
    }

    private function playTokenIsFresh(string $slug, Session $session): bool
    {
        $issuedAt = $this->storedPlayToken($slug, $session)['issued_at'];

        return $issuedAt > 0 && (now()->getTimestamp() - $issuedAt) <= self::ROUND_TTL_SECONDS;
    }

    /**
     * @return array{token:string,issued_at:int}
     */
    private function storedPlayToken(string $slug, Session $session): array
    {
        $stored = $this->state->get($session, $this->playTokenStateKey($slug));

        return [
            'token' => is_array($stored) ? (string) ($stored['token'] ?? '') : '',
            'issued_at' => is_array($stored) ? (int) ($stored['issued_at'] ?? 0) : 0,
        ];
    }

    /**
     * @return array{int, int, int, string, string, string}
     */
    private function validateSubmission(
        string $slug,
        ?User $user,
        array $payload,
        Session $session,
        string $userAgent,
        string $roundToken,
    ): array {
        $round = $this->validateRoundToken($slug, $roundToken, $user, $userAgent, $session);
        $resultToken = $this->assertResultTokenFormat((string) ($payload['result_token'] ?? ''));
        $this->assertSubmitCooldown($slug, $session);

        $score = (int) ($payload['score'] ?? 0);
        $level = (int) ($payload['level'] ?? 0);
        $clientDuration = max(1, min(7200, (int) ($payload['duration'] ?? 0)));
        $serverDuration = max(1, (int) ceil(max(0.0, microtime(true) - (float) ($round['issued_at'] ?? microtime(true)))));
        $duration = max($clientDuration, $serverDuration);
        $username = $this->resolveUsername($user, (string) ($payload['username'] ?? ''));
        $identityKey = $this->identityKey($user, $username, $session);

        if (in_array($slug, ['flags', 'mental-arithmetic'], true) && (int) ($round['level'] ?? 0) !== $level) {
            abort(response()->json(['ok' => false, 'error' => 'Round does not match the selected question count'], 422));
        }

        if ((string) ($round['identity_key'] ?? '') !== '' && ! hash_equals((string) $round['identity_key'], $identityKey)) {
            abort(response()->json(['ok' => false, 'error' => 'Round identity mismatch'], 403));
        }

        $this->assertProgressCoversScore($slug, $round, $score);
        $this->assertGameScoreIsValid($slug, $score, $level, $duration, $payload, $round);
        $this->assertUsernameIsValid($username);

        return [$score, $level, $duration, $username, $identityKey, $resultToken];
    }

    private function assertResultTokenFormat(string $token): string
    {
        $token = trim($token);

        if ($token === '' || ! preg_match('/^[a-f0-9]{32,128}$/i', $token)) {
            abort(response()->json(['ok' => false, 'error' => 'Invalid result token'], 403));
        }

        return $token;
    }

    private function resultTokenKey(string $slug, string $token): string
    {
        return sprintf('free-games:%s:result:%s', $slug, $token);
    }

    private function consumeResultToken(string $slug, string $token): void
    {
        if (! $this->rememberOnce($this->resultTokenKey($slug, $token), 180)) {
            abort(response()->json(['ok' => false, 'error' => 'Result token already used'], 409));
        }
    }

    private function assertSubmitCooldown(string $slug, Session $session): void
    {
        $lastSubmit = (int) $this->state->get($session, $this->lastSubmitStateKey($slug));

        if ($lastSubmit > 0 && (now()->getTimestamp() - $lastSubmit) < self::SUBMIT_COOLDOWN_SECONDS) {
            abort(response()->json(['ok' => false, 'error' => 'Too many requests'], 429));
        }
    }

    private function progressCeiling(string $slug, float $elapsedSeconds, ?array $round = null): int
    {
        $settings = is_array($round['settings'] ?? null) ? $round['settings'] : null;

        if ($slug === 'mental-arithmetic' && $settings !== null) {
            // An answer can never land before its own flash has finished, so half
            // the flash time already grants twice the speed the game can be
            // played at. That is far tighter than the flat fallback rate, which
            // had to cover the loosest settings the client might claim.
            $pointsPerHit = max(1, $this->mentalArithmeticPointsPerHit($settings));
            $fastestExample = max(0.5, ((int) $settings['numbers'] * (int) $settings['pause_ms'] / 1000) * 0.5);
            $rate = $pointsPerHit / $fastestExample;

            return max(1, (int) floor($elapsedSeconds * $rate) + max($pointsPerHit, (int) ceil($rate * 3)));
        }

        $rate = self::PROGRESS_RATE_PER_SECOND[$slug] ?? 4.0;

        // A short opening burst is normal play and must not be punished, so the
        // first few seconds' worth of points is granted up front. The ceiling
        // still grows only with wall clock, which is what blocks a forged
        // maximum score.
        $headStart = max(10, (int) ceil($rate * 3));

        return max(1, (int) floor($elapsedSeconds * $rate) + $headStart);
    }

    private function assertProgressCoversScore(string $slug, array $round, int $score): void
    {
        $recorded = (int) ($round['progress_score'] ?? 0);

        if ($score <= $recorded) {
            return;
        }

        $elapsed = max(0.0, microtime(true) - (float) ($round['issued_at'] ?? microtime(true)));

        if ($score <= $this->progressCeiling($slug, $elapsed, $round)) {
            return;
        }

        abort(response()->json([
            'ok' => false,
            'error' => 'Score exceeds verified progress',
        ], 422));
    }

    private function assertGameScoreIsValid(string $slug, int $score, int $level, int $duration, array $payload = [], array $round = []): void
    {
        match ($slug) {
            'colors' => $this->assertColorsScore($score, $level, $duration),
            'flags' => $this->assertFlagsScore($score, $level, $duration),
            'memory' => $this->assertMemoryScore($score, $level, $duration),
            'mental-arithmetic' => $this->assertMentalArithmeticScore(
                $duration,
                $payload,
                is_array($round['settings'] ?? null) ? $round['settings'] : null,
            ),
            default => abort(404),
        };
    }

    private function assertColorsScore(int $score, int $level, int $duration): void
    {
        $maxLevel = 30;

        if ($level < 1 || $level > $maxLevel) {
            abort(response()->json(['ok' => false, 'error' => 'Invalid level'], 422));
        }

        if ($score < 0 || $score > ($maxLevel * 10) || $score % 10 !== 0) {
            abort(response()->json(['ok' => false, 'error' => 'Invalid score'], 422));
        }

        $correctCount = intdiv($score, 10);
        if ($correctCount < max(0, $level - 1) || $correctCount > $level) {
            abort(response()->json(['ok' => false, 'error' => 'Invalid score'], 422));
        }

        if ($correctCount > 0) {
            $minDuration = (int) ceil($correctCount * (0.5 + min(0.3, max(0, ($level - 1) * 0.01))));
            if (($duration + 1) < $minDuration || ($correctCount / $duration) > 1.35) {
                abort(response()->json(['ok' => false, 'error' => 'Invalid duration'], 422));
            }
        }
    }

    private function assertMemoryScore(int $score, int $level, int $duration): void
    {
        $maxLevel = 10;

        if ($level < 1 || $level > $maxLevel) {
            abort(response()->json(['ok' => false, 'error' => 'Invalid level'], 422));
        }

        if ($score < 0 || $score > 5000 || $score % 5 !== 0) {
            abort(response()->json(['ok' => false, 'error' => 'Invalid score'], 422));
        }

        $correctCount = intdiv($score, 5);
        $completed = max(0, min($maxLevel, $level) - 1);
        $sumCompleted = (int) (($completed * ($completed + 1)) / 2) + (3 * $completed);
        $maxInCurrent = min($maxLevel, $level) + 2;
        $maxCorrect = $level >= $maxLevel ? $sumCompleted + ($maxLevel + 3) : $sumCompleted + $maxInCurrent;

        if ($correctCount > $maxCorrect) {
            abort(response()->json(['ok' => false, 'error' => 'Invalid score'], 422));
        }

        if ($correctCount > 0) {
            $minDuration = (int) ceil($correctCount * (0.35 + min(0.2, max(0, ($level - 1) * 0.01))));
            if (($duration + 1) < $minDuration || ($correctCount / $duration) > 2.5) {
                abort(response()->json(['ok' => false, 'error' => 'Invalid duration'], 422));
            }
        }
    }

    private function assertFlagsScore(int $score, int $level, int $duration): void
    {
        $allowedQuestionCounts = array_values(array_filter(
            array_map('intval', (array) config('games.free_games.flags.question_counts', [20, 30, 50, 200])),
            static fn (int $count): bool => $count > 0,
        ));

        if (! in_array($level, $allowedQuestionCounts, true)) {
            abort(response()->json(['ok' => false, 'error' => 'Invalid level'], 422));
        }

        if ($score < 0 || $score > $level) {
            abort(response()->json(['ok' => false, 'error' => 'Invalid score'], 422));
        }

        if ($score > 0) {
            $minDuration = (int) ceil($score * 0.45);

            if (($duration + 1) < $minDuration || ($score / $duration) > 2.5) {
                abort(response()->json(['ok' => false, 'error' => 'Invalid duration'], 422));
            }
        }
    }

    /**
     * The settings come from the round the server issued, never from the submit
     * payload: the client may only report how many answers it got right.
     */
    private function assertMentalArithmeticScore(int $duration, array $payload, ?array $settings): void
    {
        if ($settings === null) {
            abort(response()->json(['ok' => false, 'error' => 'Round carries no verified setup'], 422));
        }

        $numbers = (int) $settings['numbers'];
        $examples = (int) $settings['examples'];
        $pauseMs = (int) $settings['pause_ms'];

        $correctCount = $payload['correct_count'] ?? null;

        if (! is_int($correctCount) || $correctCount < 0 || $correctCount > $examples) {
            abort(response()->json(['ok' => false, 'error' => 'Invalid correct count'], 422));
        }

        $pointsPerHit = $this->mentalArithmeticPointsPerHit($settings);
        $tier = $this->mentalArithmeticTier($settings);

        $score = $payload['score'] ?? null;

        if (! is_int($score) || $score !== $correctCount * $pointsPerHit) {
            abort(response()->json(['ok' => false, 'error' => 'Invalid score'], 422));
        }

        $level = $payload['level'] ?? null;

        if (! is_int($level) || $level !== $tier) {
            abort(response()->json(['ok' => false, 'error' => 'Invalid level'], 422));
        }

        $durationSeconds = $payload['duration_seconds'] ?? null;

        if (! is_int($durationSeconds) || $durationSeconds < 0 || $durationSeconds !== ($payload['duration'] ?? null)) {
            abort(response()->json(['ok' => false, 'error' => 'Invalid duration'], 422));
        }

        $secondsPerExample = ($numbers * $pauseMs) / 1000;
        $minDuration = (int) floor($correctCount * $secondsPerExample * 0.5);
        $maxDuration = 3 * $examples * ($secondsPerExample + 30);

        if ($duration < $minDuration
            || $duration > $maxDuration
            || ($score / max($duration, 1)) > 25) {
            abort(response()->json(['ok' => false, 'error' => 'Invalid duration'], 422));
        }
    }

    /**
     * @return array{operation: string, law: string, digits: int, numbers: int, examples: int, pause_ms: int}
     */
    private function normalizeMentalArithmeticSettings(mixed $raw): array
    {
        $raw = is_array($raw) ? $raw : [];

        $operation = $raw['operation'] ?? null;
        $law = $raw['law'] ?? null;
        $digits = $raw['digits'] ?? null;
        $numbers = $raw['numbers'] ?? null;
        $examples = $raw['examples'] ?? null;
        $pauseMs = $raw['pause_ms'] ?? null;

        $chained = in_array($operation, ['add', 'sub', 'addsub'], true);

        $valid = ($chained || in_array($operation, ['multiply', 'divide'], true))
            && in_array($examples, self::MA_EXAMPLE_PRESETS, true)
            && in_array($pauseMs, self::MA_PAUSE_PRESETS, true)
            && ($chained
                ? in_array($law, ['simple', 'five', 'ten', 'mix'], true)
                    && in_array($digits, [1, 2, 3], true)
                    && in_array($numbers, self::MA_CHAIN_PRESETS, true)
                : $law === 'simple' && in_array($digits, [1, 2], true) && $numbers === 2);

        if (! $valid) {
            abort(response()->json(['ok' => false, 'error' => 'Invalid settings'], 422));
        }

        return [
            'operation' => (string) $operation,
            'law' => (string) $law,
            'digits' => (int) $digits,
            'numbers' => (int) $numbers,
            'examples' => (int) $examples,
            'pause_ms' => (int) $pauseMs,
        ];
    }

    private function mentalArithmeticPointsPerHit(array $settings): int
    {
        return (int) round(10 * $this->mentalArithmeticDifficulty($settings));
    }

    private function mentalArithmeticTier(array $settings): int
    {
        return max(1, min(10, (int) round(2 * $this->mentalArithmeticDifficulty($settings))));
    }

    private function mentalArithmeticDifficulty(array $settings): float
    {
        $operation = (string) ($settings['operation'] ?? '');
        $law = (string) ($settings['law'] ?? '');
        $digits = (int) ($settings['digits'] ?? 0);
        $numbers = (int) ($settings['numbers'] ?? 0);
        $pauseMs = (int) ($settings['pause_ms'] ?? 0);

        $lawMult = match ($operation) {
            'multiply', 'divide' => 1.8,
            default => match ($law) {
                'five' => 1.3,
                'ten' => 1.6,
                'mix' => 2.0,
                default => 1.0,
            },
        };

        $digitMult = match ($digits) {
            2 => 1.6,
            3 => 2.2,
            default => 1.0,
        };

        $lengthMult = in_array($operation, ['add', 'sub', 'addsub'], true) ? 1 + ($numbers - 2) * 0.05 : 1.0;

        $speedMult = match (true) {
            $pauseMs <= 300 => 1.6,
            $pauseMs <= 600 => 1.4,
            $pauseMs <= 1000 => 1.2,
            $pauseMs <= 2000 => 1.0,
            default => 0.8,
        };

        return $lawMult * $digitMult * $lengthMult * $speedMult;
    }

    private function assertUsernameIsValid(string $username): void
    {
        if ($username === '') {
            abort(response()->json(['ok' => false, 'error' => 'Username is required'], 422));
        }

        if ($this->containsBadWord($username)) {
            abort(response()->json(['ok' => false, 'error' => 'Username contains forbidden words'], 422));
        }
    }

    /**
     * A signed-in player is published under the public handle they chose, never under
     * the account's `name`: leaderboards are guest-visible and the account name is
     * often a real full name, which the privacy text does not disclose as published
     * (owner decision O-71). Preferring the incoming value let any player put another
     * registered user's exact display name on the board, so it stays a fallback for
     * guests only. `profile.display_name` is not a fallback either: registration seeds
     * it from `name` (UserAuthService::80,218), so it republishes the same real name.
     */
    private function resolveUsername(?User $user, string $incoming): string
    {
        $value = $user
            ? (string) ($user->username ?: 'user-'.UserPublicId::fromInternalId($user->getKey()))
            : trim($incoming);

        $value = trim(strip_tags($value));
        $value = preg_replace('/\s+/u', ' ', $value) ?? $value;
        $value = preg_replace('/[^\p{L}\p{N} ._-]+/u', '', $value) ?? $value;
        $value = preg_replace('/[\x{115F}\x{1160}\x{3164}\x{FFA0}]+/u', '', $value) ?? $value;
        $value = trim($value);

        if (mb_strlen($value) > 64) {
            $value = mb_substr($value, 0, 64);
        }

        return $value;
    }

    private function containsBadWord(string $value): bool
    {
        $normalized = $this->normalizeFilterValue($value);
        if ($normalized['compact'] === '') {
            return false;
        }

        $padded = ' '.$normalized['spaced'].' ';

        foreach ($this->badWordsPayload() as $entry) {
            $word = is_array($entry) ? (string) ($entry['word'] ?? '') : (string) $entry;
            $bad = $this->normalizeFilterValue($word);

            if ($bad['compact'] === '') {
                continue;
            }

            $found = is_array($entry) && ($entry['inside'] ?? false) === true
                ? str_contains($normalized['compact'], $bad['compact'])
                : str_contains($padded, ' '.$bad['spaced'].' ');

            if ($found) {
                return true;
            }
        }

        return false;
    }

    /**
     * @return array{spaced: string, compact: string}
     */
    private function normalizeFilterValue(string $value): array
    {
        $spaced = preg_replace('/[\t\n\x0B\f\r]+/', ' ', $value) ?? $value;
        $spaced = Normalizer::normalize($spaced, Normalizer::FORM_KC) ?: $spaced;
        $spaced = preg_replace('/[\p{C}\x{2800}\x{3164}\x{FFA0}\x{115F}\x{1160}\x{034F}\x{17B4}\x{17B5}\x{FE00}-\x{FE0F}\x{180B}-\x{180F}\x{E0100}-\x{E01EF}]+/u', '', $spaced) ?? $spaced;
        $spaced = mb_strtolower(trim($spaced));
        $spaced = preg_replace('/[^\p{L}\p{N}]+/u', ' ', $spaced) ?? $spaced;
        $spaced = preg_replace('/\s+/u', ' ', $spaced) ?? $spaced;
        $spaced = trim($spaced);

        return ['spaced' => $spaced, 'compact' => str_replace(' ', '', $spaced)];
    }

    private function bestScore(string $slug, string $identityKey): ?array
    {
        $entry = $this->bestEntry($slug, $identityKey);

        if (! $entry) {
            return null;
        }

        return [
            'score' => (int) ($entry['score'] ?? 0),
            'duration' => (int) ($entry['time'] ?? 0),
        ];
    }

    private function bestEntry(string $slug, string $identityKey): ?array
    {
        try {
            $ranking = FreeGameRanking::query()
                ->where('game_slug', $slug)
                ->where('identity_key', $identityKey)
                ->first();
        } catch (\Throwable) {
            return $this->readEntry($slug, $identityKey);
        }

        if (! $ranking) {
            return null;
        }

        return [
            'username' => (string) $ranking->username,
            'level' => (int) $ranking->level,
            'score' => (int) $ranking->score,
            'time' => (int) $ranking->duration_seconds,
        ];
    }

    private function isBetter(int $score, int $duration, int $refScore, int $refDuration): bool
    {
        return $score > $refScore || ($score === $refScore && $duration < $refDuration);
    }

    private function leaderboardKey(string $slug): string
    {
        return sprintf('free-games:%s:leaders', $slug);
    }

    private function entryKey(string $slug, string $identityKey): string
    {
        return sprintf('free-games:%s:entry:%s', $slug, $identityKey);
    }

    private function playTokenStateKey(string $slug): string
    {
        return sprintf('free-games:%s:play-token', $slug);
    }

    private function roundTokenStateKey(string $slug): string
    {
        return sprintf('free-games:%s:round-token', $slug);
    }

    private function roundsStateKey(string $slug): string
    {
        return sprintf('free-games:%s:rounds', $slug);
    }

    private function lastSubmitStateKey(string $slug): string
    {
        return sprintf('free-games:%s:last-submit', $slug);
    }

    /**
     * The browser a guest row belongs to. It outlives the session on purpose: the
     * session lasts `session.lifetime` minutes, so a session-only binding handed the
     * same visitor a new identity on every visit — a new row, a new leaderboard slot
     * under the same name, and the personal best from yesterday lost.
     */
    private function sessionBindingHash(Session $session): string
    {
        return GuestBinding::hash($session);
    }

    /**
     * A guest row belongs to the browser that created it. Keying it on the name
     * alone let any visitor overwrite a stranger's score by typing their name,
     * and let anyone read that score back by guessing one.
     */
    private function identityKey(?User $user, string $username, ?Session $session): string
    {
        if ($user) {
            return 'u:'.$user->getKey();
        }

        if ($session === null) {
            abort(response()->json(['ok' => false, 'error' => 'Guest identity requires a session'], 403));
        }

        return $this->guestIdentityKey($username, $this->sessionBindingHash($session));
    }

    private function guestIdentityKey(string $username, string $bindingHash): string
    {
        return 'g:'.sha1(mb_strtolower($username).'|'.$bindingHash);
    }

    private function compositeScore(int $score, int $duration): int
    {
        return ($score * 100000) - min($duration, 99999);
    }

    private function writeLeaderboardEntry(string $slug, string $identityKey, array $entry): void
    {
        try {
            $ttl = $this->cacheTtlSeconds();

            Redis::hMSet($this->entryKey($slug, $identityKey), [
                'username' => (string) ($entry['username'] ?? ''),
                'level' => (int) ($entry['level'] ?? 0),
                'score' => (int) ($entry['score'] ?? 0),
                'time' => (int) ($entry['time'] ?? 0),
            ]);
            Redis::expire($this->entryKey($slug, $identityKey), $ttl);
            Redis::zAdd(
                $this->leaderboardKey($slug),
                $this->compositeScore((int) ($entry['score'] ?? 0), (int) ($entry['time'] ?? 0)),
                $identityKey,
            );
            Redis::expire($this->leaderboardKey($slug), $ttl);
        } catch (\Throwable) {
            // Redis is an accelerator only.
        }
    }

    /**
     * Removes an identity from the served leaderboard. Deleting the row alone never reached the
     * sorted set, so a removed score kept being served until the set happened to be empty.
     */
    public function forgetLeaderboardEntry(string $slug, string $identityKey): void
    {
        try {
            Redis::zRem($this->leaderboardKey($slug), $identityKey);
            Redis::del($this->entryKey($slug, $identityKey));
        } catch (\Throwable) {
            // Redis is an accelerator only.
        }

        try {
            $cacheKey = $this->topRankingsCacheKey($slug, self::RATINGS_DEPTH);
            Cache::forget($cacheKey);
            Cache::forget($cacheKey.':stale');
        } catch (\Throwable) {
            // The assembled list expires on its own within a minute.
        }

        if (in_array($slug, array_column(GameContentService::ODD_ONE_OUT_BOARDS, 'slug'), true)) {
            try {
                $this->hubCache->forgetOddOneOutBoards();
            } catch (\Throwable) {
                // The hub memo expires on its own within a minute.
            }
        }
    }

    private function cacheTtlSeconds(): int
    {
        return max(1, (int) config('games.free_game_rankings.cache_ttl_days', 30)) * 86400;
    }

    private function readEntry(string $slug, string $identityKey): ?array
    {
        try {
            $entry = Redis::hGetAll($this->entryKey($slug, $identityKey));
        } catch (\Throwable) {
            return null;
        }

        if (! is_array($entry) || $entry === []) {
            return null;
        }

        return [
            'username' => (string) ($entry['username'] ?? ''),
            'level' => (int) ($entry['level'] ?? 0),
            'score' => (int) ($entry['score'] ?? 0),
            'time' => (int) ($entry['time'] ?? 0),
        ];
    }

    private function readLeaderboardFromRedis(string $slug): array
    {
        try {
            $members = Redis::zRevRange($this->leaderboardKey($slug), 0, self::LEADERBOARD_LIMIT - 1);
        } catch (\Throwable) {
            return [];
        }

        if (! is_array($members) || $members === []) {
            return [];
        }

        $items = [];

        foreach ($members as $member) {
            $entry = $this->readEntry($slug, (string) $member);

            // An expired or missing hash behind a live member would silently shorten the board.
            // Returning nothing sends the caller to the database rebuild, which restores both.
            if (! $entry || $entry['username'] === '') {
                return [];
            }

            $items[] = $entry;
        }

        return $items;
    }

    private function rebuildLeaderboardFromDatabase(string $slug): array
    {
        try {
            $rows = FreeGameRanking::query()
                ->where('game_slug', $slug)
                ->whereNotExists(fn (Builder $query): Builder => $query->selectRaw('1')
                    ->from('users')
                    ->whereColumn('users.id', 'free_game_rankings.user_id')
                    ->whereNotNull('users.deleted_at'))
                ->orderByDesc('score')
                ->orderBy('duration_seconds')
                ->orderBy('updated_at')
                ->limit(200)
                ->get();
        } catch (\Throwable) {
            return [];
        }

        if ($rows->isEmpty()) {
            return [];
        }

        try {
            Redis::del($this->leaderboardKey($slug));
        } catch (\Throwable) {
            // ignore
        }

        $items = [];
        foreach ($rows as $row) {
            $entry = [
                'username' => (string) $row->username,
                'level' => (int) $row->level,
                'score' => (int) $row->score,
                'time' => (int) $row->duration_seconds,
            ];

            $this->writeLeaderboardEntry($slug, (string) $row->identity_key, $entry);
            $items[] = $entry;

            if (count($items) >= self::LEADERBOARD_LIMIT) {
                break;
            }
        }

        return $items;
    }

    private function personalBest(string $slug, ?User $user, ?string $username = null, ?Session $session = null): ?array
    {
        $resolvedUsername = $this->resolveUsername($user, (string) $username);

        if ($resolvedUsername === '') {
            return null;
        }

        // Without the session there is no way to tell whose guest row this is,
        // and answering anyway would turn the endpoint into a score oracle over
        // first names.
        if (! $user && $session === null) {
            return null;
        }

        if ($user) {
            return $this->bestEntry($slug, $this->identityKey($user, $resolvedUsername, $session));
        }

        if ($this->containsBadWord($resolvedUsername)) {
            return null;
        }

        $bindingHash = GuestBinding::existingHash($session);

        return $bindingHash === null ? null : $this->bestEntry($slug, $this->guestIdentityKey($resolvedUsername, $bindingHash));
    }

    private function withRanks(array $items): array
    {
        return array_values(array_map(
            static fn (array $item, int $index): array => [
                ...$item,
                'rank' => $index + 1,
            ],
            $items,
            array_keys($items),
        ));
    }

    private function rememberOnce(string $key, int $ttlSeconds): bool
    {
        try {
            return (bool) Redis::set($key, 1, 'EX', $ttlSeconds, 'NX');
        } catch (\Throwable) {
            return cache()->add($key, true, now()->addSeconds($ttlSeconds));
        }
    }

    private function forgetOnce(string $key): void
    {
        try {
            Redis::del($key);
        } catch (\Throwable) {
        }

        cache()->forget($key);
    }

    private function roundLevel(string $slug, int $requestedLevel): int
    {
        if ($slug === 'mental-arithmetic') {
            if ($requestedLevel < 1 || $requestedLevel > 10) {
                abort(response()->json(['ok' => false, 'error' => 'Invalid level'], 422));
            }

            return $requestedLevel;
        }

        if ($slug !== 'flags') {
            return 1;
        }

        $allowed = array_values(array_filter(
            array_map('intval', (array) config('games.free_games.flags.question_counts', [20, 30, 50, 200])),
            static fn (int $count): bool => $count > 0,
        ));

        if (! in_array($requestedLevel, $allowed, true)) {
            abort(response()->json(['ok' => false, 'error' => 'Invalid question count'], 422));
        }

        return $requestedLevel;
    }

    private function normalizeUserAgent(string $userAgent): string
    {
        $value = trim($userAgent);

        return $value !== '' ? $value : 'unknown-user-agent';
    }

    private function roundTokenCacheKey(string $slug, string $roundToken): string
    {
        return sprintf('free-games:%s:round:%s', $slug, $roundToken);
    }

    private function submittedResultCacheKey(string $slug, string $roundToken): string
    {
        return sprintf('free-games:%s:submitted:%s', $slug, sha1($roundToken));
    }

    private function storeRoundState(string $key, array $payload, int $ttlSeconds): void
    {
        cache()->put($key, $payload, now()->addSeconds($ttlSeconds));
    }

    private function forgetRoundState(string $key): void
    {
        cache()->forget($key);
    }

    private function trackRound(string $slug, Session $session, string $roundToken): void
    {
        $this->state->exclusively($session, $this->roundsStateKey($slug), function () use ($slug, $session, $roundToken): void {
            $tokens = [$roundToken, ...$this->trackedRoundTokens($slug, $session)];

            foreach (array_slice($tokens, self::TRACKED_ROUNDS) as $evicted) {
                $this->forgetRoundState($this->roundTokenCacheKey($slug, $evicted));
            }

            $this->state->put($session, $this->roundsStateKey($slug), array_slice($tokens, 0, self::TRACKED_ROUNDS), self::ROUND_TTL_SECONDS);
            $this->state->put($session, $this->roundTokenStateKey($slug), $roundToken, self::ROUND_TTL_SECONDS);
        });
    }

    private function forgetRound(string $slug, Session $session, string $roundToken): void
    {
        $this->forgetRoundState($this->roundTokenCacheKey($slug, $roundToken));

        $this->state->exclusively($session, $this->roundsStateKey($slug), function () use ($slug, $session, $roundToken): void {
            $tokens = array_values(array_filter(
                $this->trackedRoundTokens($slug, $session),
                static fn (string $token): bool => ! hash_equals($token, $roundToken),
            ));

            $this->state->put($session, $this->roundsStateKey($slug), $tokens, self::ROUND_TTL_SECONDS);

            if (hash_equals((string) $this->state->get($session, $this->roundTokenStateKey($slug)), $roundToken)) {
                $this->state->forget($session, $this->roundTokenStateKey($slug));
            }
        });
    }

    /**
     * @return list<string>
     */
    private function trackedRoundTokens(string $slug, Session $session): array
    {
        $stored = $this->state->get($session, $this->roundsStateKey($slug));
        $candidates = [
            ...(is_array($stored) ? $stored : []),
            $this->state->get($session, $this->roundTokenStateKey($slug)),
        ];
        $tokens = [];

        foreach ($candidates as $candidate) {
            $token = is_string($candidate) ? trim($candidate) : '';

            if ($token !== '' && ! in_array($token, $tokens, true)) {
                $tokens[] = $token;
            }
        }

        return $tokens;
    }

    private function isSubmittedResult(string $slug, string $roundToken, string $resultToken): bool
    {
        $resultToken = trim($resultToken);

        if ($roundToken === '' || $resultToken === '') {
            return false;
        }

        $submitted = cache()->get($this->submittedResultCacheKey($slug, $roundToken));

        return is_string($submitted) && hash_equals($submitted, sha1($resultToken));
    }

    private function rememberSubmittedResult(string $slug, string $roundToken, string $resultToken): void
    {
        cache()->put(
            $this->submittedResultCacheKey($slug, $roundToken),
            sha1($resultToken),
            now()->addSeconds(self::SUBMITTED_RESULT_TTL_SECONDS),
        );
    }

    private function validateRoundToken(
        string $slug,
        string $roundToken,
        ?User $user,
        string $userAgent,
        Session $session,
    ): array {
        $roundToken = trim($roundToken);
        $tracked = array_filter(
            $this->trackedRoundTokens($slug, $session),
            static fn (string $token): bool => $roundToken !== '' && hash_equals($token, $roundToken),
        );

        if ($tracked === []) {
            abort(response()->json(['ok' => false, 'error' => 'Invalid round token'], 403));
        }

        $state = $this->peekRoundState($this->roundTokenCacheKey($slug, $roundToken));

        if (! is_array($state) || $state === []) {
            abort(response()->json(['ok' => false, 'error' => 'Round has expired or was already submitted'], 409));
        }

        if ((string) ($state['session_binding_hash'] ?? '') !== $this->sessionBindingHash($session)) {
            abort(response()->json(['ok' => false, 'error' => 'Round session mismatch'], 403));
        }

        if ((string) ($state['user_agent_hash'] ?? '') !== sha1($this->normalizeUserAgent($userAgent))) {
            abort(response()->json(['ok' => false, 'error' => 'Round user agent mismatch'], 403));
        }

        $expectedUserId = (int) ($state['user_id'] ?? 0);

        if ($expectedUserId > 0 && $expectedUserId !== (int) ($user?->getKey() ?? 0)) {
            abort(response()->json(['ok' => false, 'error' => 'Round user mismatch'], 403));
        }

        return $state;
    }

    private function peekRoundState(string $key): ?array
    {
        $payload = cache()->get($key);

        return is_array($payload) ? $payload : null;
    }
}
