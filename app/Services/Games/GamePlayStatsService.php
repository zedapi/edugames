<?php

namespace App\Services\Games;

use App\Http\Middleware\RecordVisitorAnalytics;
use App\Models\ContentSet;
use App\Models\DailyGameStat;
use App\Services\Analytics\DailyAnalyticsService;
use App\Support\ApiResponse;
use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Contracts\Session\Session;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Cache;

class GamePlayStatsService
{
    /**
     * Short TTL for the aggregated demo play counts shown on the public hubs.
     * Keeps the unbounded SUM off the hot path without noticeably ageing the
     * displayed counters.
     */
    private const DEMO_PLAY_COUNTS_TTL_SECONDS = 300;

    private const OUTSTANDING_PLAY_TOKENS = 4;

    public function __construct(
        private readonly DailyAnalyticsService $analytics,
        private readonly GameSessionState $state,
        private readonly PlayCooldown $cooldown,
    ) {}

    public function tryRecordDemoPlay(
        string $demoSlug,
        string $gameKey,
        string $context = DailyAnalyticsService::CONTEXT_DEMO,
        ?Closure $admit = null,
        ?string $unboundGuest = null,
    ): bool {
        $slug = trim($demoSlug);

        if ($slug === '' || $this->requestedByCrawler()) {
            return true;
        }

        return $this->countOnce(
            'demo:'.$context.':'.$gameKey.':'.$slug,
            fn (): bool => ($admit !== null && ! $admit()) || $this->analytics->tryRecordGamePlay(
                $context,
                $gameKey,
                $slug,
            ),
            $unboundGuest,
        );
    }

    /**
     * @param  array<int, string>  $demoSlugs
     * @return array<string, int>
     */
    public function demoPlayCounts(
        array $demoSlugs,
        string $gameKey,
        string $context = DailyAnalyticsService::CONTEXT_DEMO,
    ): array {
        $slugs = collect($demoSlugs)
            ->map(fn ($slug): string => trim((string) $slug))
            ->filter()
            ->unique()
            ->values();

        if ($slugs->isEmpty()) {
            return [];
        }

        $keys = $slugs->sort()->values()->all();
        $today = CarbonImmutable::today();
        // The fold generation is part of the key: when the flush lands yesterday's row
        // the cached prior/today split no longer carries that day on either side, so a
        // key that survived the fold would under-report until its TTL expired.
        $cacheKey = sprintf(
            'games:demo-plays:%s:%s:%s:%d:%s',
            $context,
            $gameKey,
            $today->format('Ymd'),
            $this->analytics->foldVersion(),
            md5(implode('|', $keys)),
        );

        $persisted = Cache::remember(
            $cacheKey,
            now()->addSeconds(self::DEMO_PLAY_COUNTS_TTL_SECONDS),
            fn (): array => $this->withLegacyDemoPlays($gameKey, $keys, DailyGameStat::query()
                ->toBase()
                ->select('subject_key')
                ->selectRaw('SUM(CASE WHEN stat_date < ? THEN plays_count ELSE 0 END) as prior_plays', [$today->toDateString()])
                ->selectRaw('SUM(CASE WHEN stat_date = ? THEN plays_count ELSE 0 END) as today_plays', [$today->toDateString()])
                ->where('game_context', $context)
                ->where('game_key', $gameKey)
                ->whereIn('subject_key', $keys)
                ->groupBy('subject_key')
                ->get()
                ->mapWithKeys(fn (object $row): array => [
                    (string) ($row->subject_key ?? '') => [
                        'prior' => (int) ($row->prior_plays ?? 0),
                        'today' => (int) ($row->today_plays ?? 0),
                    ],
                ])
                ->all()),
        );

        // Today's plays only reach daily_game_stats on the next flush, so without
        // the Redis-side total a demo that was just played still reads as zero.
        // The flush writes today's row with max() semantics, so the two sources
        // are reconciled with max() rather than added.
        $pending = $this->analytics->pendingDemoCounts($keys, $gameKey, $context);
        $counts = [];

        foreach ($keys as $slug) {
            $counts[$slug] = (int) ($persisted[$slug]['prior'] ?? 0)
                + max((int) ($persisted[$slug]['today'] ?? 0), (int) ($pending[$slug] ?? 0));
        }

        return $counts;
    }

    public function recordPlay(ContentSet $set, string $gameKey): void
    {
        $setId = (int) $set->getKey();

        if ($setId <= 0 || $this->requestedByCrawler() || ! $this->cooldown->claim('set:'.$setId)) {
            return;
        }

        $this->analytics->recordGamePlay(
            DailyAnalyticsService::CONTEXT_CONTENT_SET,
            $gameKey,
            (string) $setId,
            $setId,
        );
    }

    public function tryRecordPlay(ContentSet $set, string $gameKey): bool
    {
        $setId = (int) $set->getKey();

        if ($setId <= 0 || $this->requestedByCrawler()) {
            return true;
        }

        return $this->countOnce('set:'.$setId, fn (): bool => $this->analytics->tryRecordGamePlay(
            DailyAnalyticsService::CONTEXT_CONTENT_SET,
            $gameKey,
            (string) $setId,
            $setId,
        ));
    }

    public function issuePlayToken(ContentSet $set, string $gameKey, Session $session): string
    {
        $token = bin2hex(random_bytes(20));
        $key = $this->playTokenStateKey($set, $gameKey);

        $this->state->exclusively($session, $key, function () use ($session, $key, $token): void {
            $outstanding = array_slice([$token, ...$this->outstandingPlayTokens($session, $key)], 0, self::OUTSTANDING_PLAY_TOKENS);

            $this->state->put($session, $key.':outstanding', $outstanding, $this->state->sessionLifetimeSeconds());
            $this->state->put($session, $key, $token, $this->state->sessionLifetimeSeconds());
        });

        return $token;
    }

    /**
     * The read-only half of `recordTokenedPlay()`: it answers whether this token would
     * be spent, without spending it, so a refusal may be decided before the spend.
     */
    public function hasOutstandingPlayToken(ContentSet $set, string $gameKey, string $token, Session $session): bool
    {
        if ($token === '') {
            return false;
        }

        foreach ($this->outstandingPlayTokens($session, $this->playTokenStateKey($set, $gameKey)) as $issued) {
            if (hash_equals($issued, $token)) {
                return true;
            }
        }

        return false;
    }

    public function recordTokenedPlay(ContentSet $set, string $gameKey, string $token, Session $session): bool
    {
        $key = $this->playTokenStateKey($set, $gameKey);

        return $token !== '' && $this->state->exclusively($session, $key, function () use ($set, $gameKey, $session, $key, $token): bool {
            $outstanding = $this->outstandingPlayTokens($session, $key);
            $remaining = array_values(array_filter($outstanding, static fn (string $issued): bool => ! hash_equals($issued, $token)));

            if (count($remaining) === count($outstanding)) {
                return false;
            }

            if (! $this->tryRecordPlay($set, $gameKey)) {
                abort(ApiResponse::error('play_not_recorded', 'errors.server_error', 503));
            }

            $this->state->put($session, $key.':outstanding', $remaining, $this->state->sessionLifetimeSeconds());

            if (hash_equals((string) $this->state->get($session, $key), $token)) {
                $this->state->forget($session, $key);
            }

            return true;
        });
    }

    /**
     * @param  Closure(): bool  $record
     */
    private function countOnce(string $subject, Closure $record, ?string $unboundGuest = null): bool
    {
        if (! $this->cooldown->claim($subject, $unboundGuest)) {
            return true;
        }

        if ($record()) {
            return true;
        }

        $this->cooldown->release($subject, $unboundGuest);

        return false;
    }

    private function requestedByCrawler(): bool
    {
        return RecordVisitorAnalytics::isBotAgent(request()->userAgent());
    }

    /**
     * @return list<string>
     */
    private function outstandingPlayTokens(Session $session, string $key): array
    {
        $stored = $this->state->get($session, $key.':outstanding');
        $tokens = [];

        foreach ([...(is_array($stored) ? $stored : []), $this->state->get($session, $key)] as $candidate) {
            if (is_string($candidate) && $candidate !== '' && ! in_array($candidate, $tokens, true)) {
                $tokens[] = $candidate;
            }
        }

        return $tokens;
    }

    public function mergePendingCounts(Collection $sets, string $gameKey): Collection
    {
        $setIds = $sets->pluck('id')->map(fn ($value): int => (int) $value)->all();

        $pending = $this->pendingCounts($setIds, $gameKey);
        $todayPersisted = $this->todayContentSetCounts($setIds, $gameKey);

        return $sets->each(function (ContentSet $set) use ($pending, $todayPersisted): void {
            $id = (int) $set->getKey();
            $today = (int) ($todayPersisted[$id] ?? 0);

            $set->setAttribute(
                'display_plays_count',
                max(0, (int) ($set->plays_count ?? 0) - $today) + max($today, (int) ($pending[$id] ?? 0)),
            );
        });
    }

    /**
     * @param  array<int, string>  $slugs
     * @param  array<string, array{prior: int, today: int}>  $persisted
     * @return array<string, array{prior: int, today: int}>
     */
    private function withLegacyDemoPlays(string $gameKey, array $slugs, array $persisted): array
    {
        foreach ((array) config('games.legacy_demo_plays.'.$gameKey, []) as $slug => $source) {
            $legacyKey = trim((string) data_get($source, 'free_game_key', ''));
            $until = trim((string) data_get($source, 'until', ''));

            if (! in_array((string) $slug, $slugs, true) || $legacyKey === '' || $until === '') {
                continue;
            }

            $legacy = (int) DailyGameStat::query()
                ->toBase()
                ->where('game_context', DailyAnalyticsService::CONTEXT_FREE_GAME)
                ->where('game_key', $legacyKey)
                ->whereDate('stat_date', '<=', $until)
                ->sum('plays_count');

            $persisted[(string) $slug] = [
                'prior' => (int) ($persisted[(string) $slug]['prior'] ?? 0) + $legacy,
                'today' => (int) ($persisted[(string) $slug]['today'] ?? 0),
            ];
        }

        return $persisted;
    }

    public function flush(?CarbonInterface $date = null, ?string $gameKey = null): int
    {
        $targetDate = $date
            ? CarbonImmutable::instance($date)->startOfDay()
            : CarbonImmutable::yesterday();

        return (int) data_get($this->analytics->flush($targetDate), 'game_stats', 0);
    }

    /**
     * @param  array<int>  $setIds
     * @return array<int, int>
     */
    public function pendingCounts(array $setIds, string $gameKey): array
    {
        return $this->analytics->pendingContentSetCounts($setIds, $gameKey);
    }

    /**
     * @param  array<int>  $setIds
     * @return array<int, int>
     */
    private function todayContentSetCounts(array $setIds, string $gameKey): array
    {
        $ids = array_values(array_filter(
            array_map(fn ($id): int => (int) $id, $setIds),
            fn (int $id): bool => $id > 0,
        ));

        if ($ids === []) {
            return [];
        }

        return DailyGameStat::query()
            ->toBase()
            ->where('game_context', DailyAnalyticsService::CONTEXT_CONTENT_SET)
            ->where('game_key', $gameKey)
            ->where('stat_date', CarbonImmutable::today()->toDateString())
            ->whereIn('content_set_id', $ids)
            ->pluck('plays_count', 'content_set_id')
            ->map(fn ($value): int => (int) $value)
            ->all();
    }

    private function playTokenStateKey(ContentSet $set, string $gameKey): string
    {
        return sprintf('game-play:%s:token', sha1('set:'.(int) $set->getKey().'|'.$gameKey));
    }
}
