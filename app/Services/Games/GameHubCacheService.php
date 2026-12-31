<?php

namespace App\Services\Games;

use App\Models\ContentSet;
use App\Services\Analytics\DailyAnalyticsService;
use App\Support\BannedAccounts;
use Closure;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;

class GameHubCacheService
{
    private const ODD_ONE_OUT_BOARDS_KEY = 'games:odd-one-out:hub-boards';

    private const PUBLIC_GENERATION_KEY = 'games:hub:public:generation';

    private ?Repository $resolvedStore = null;

    public function __construct(
        private readonly DailyAnalyticsService $analytics,
        private readonly BannedAccounts $bannedAccounts,
    ) {}

    /**
     * @param  Closure(): array<string, mixed>  $resolver
     * @return array<string, mixed>
     */
    public function rememberOddOneOutBoards(Closure $resolver): array
    {
        return $this->store()->remember(self::ODD_ONE_OUT_BOARDS_KEY, 60, $resolver);
    }

    public function forgetOddOneOutBoards(): void
    {
        $this->store()->forget(self::ODD_ONE_OUT_BOARDS_KEY);
    }

    /**
     * One shared entry for guests and signed-in users. Ranked by plays_count, which the
     * daily fold raises without a model event, so the fold generation is part of the key.
     */
    public function rememberPublicPage(string $gameKey, array $filters, int $page, int $perPage, Closure $resolver): array
    {
        $version = $this->publicVersion($gameKey);
        $cacheKey = sprintf(
            'games:hub:%s:public:plays:f%d:v%s:page:%d:per:%d:%s',
            $gameKey,
            $this->analytics->foldVersion(),
            $version,
            $page,
            $perPage,
            $this->filterHash($filters),
        );

        return $this->rememberPayload($cacheKey, $resolver);
    }

    public function rememberOwnerPage(string $gameKey, int $ownerId, array $filters, int $page, int $perPage, Closure $resolver): array
    {
        $version = $this->currentVersion($this->privateVersionKey($gameKey, $ownerId));
        $cacheKey = sprintf(
            'games:hub:%s:owner:user:%d:v%d:page:%d:per:%d:%s',
            $gameKey,
            $ownerId,
            $version,
            $page,
            $perPage,
            $this->filterHash($filters),
        );

        return $this->rememberPayload($cacheKey, $resolver);
    }

    /**
     * The distinct languages present in a hub tab. Keyed by the same version as
     * that tab's pages, so any set mutation invalidates it too. The public tab
     * is not keyed per user because its scope ignores the viewer; the owner tab
     * is, because its scope is the owner's own sets.
     */
    public function rememberLanguageOptions(string $gameKey, string $tab, ?int $ownerId, Closure $resolver): array
    {
        $cacheKey = $tab === 'public'
            ? sprintf(
                'games:hub:%s:languages:public:v%s',
                $gameKey,
                $this->publicVersion($gameKey),
            )
            : sprintf(
                'games:hub:%s:languages:owner:user:%d:v%d',
                $gameKey,
                (int) $ownerId,
                $this->currentVersion($this->privateVersionKey($gameKey, (int) $ownerId)),
            );

        return $this->rememberPayload($cacheKey, $resolver);
    }

    /**
     * The subjects that actually have sets per grade in a hub tab, so the
     * filter only ever offers subjects that will return results. Scoped and
     * versioned exactly like rememberLanguageOptions.
     */
    public function rememberSubjectAvailability(string $gameKey, string $tab, ?int $ownerId, Closure $resolver): array
    {
        $cacheKey = $tab === 'public'
            ? sprintf(
                'games:hub:%s:subjects:public:v%s',
                $gameKey,
                $this->publicVersion($gameKey),
            )
            : sprintf(
                'games:hub:%s:subjects:owner:user:%d:v%d',
                $gameKey,
                (int) $ownerId,
                $this->currentVersion($this->privateVersionKey($gameKey, (int) $ownerId)),
            );

        return $this->rememberPayload($cacheKey, $resolver);
    }

    /**
     * @param  Closure(): array<string, array{uuid: string, title: string, image: array{src: string, srcset: string, width: int, height: int}|null}>  $resolver
     * @return array<string, array{uuid: string, title: string, image: array{src: string, srcset: string, width: int, height: int}|null}>
     */
    public function rememberHomeCardPool(string $gameKey, string $pool, string $language, Closure $resolver): array
    {
        $store = $this->store();
        $cacheKey = sprintf(
            'games:hub:%s:home-cards:%s:%s:v%s',
            $gameKey,
            $pool,
            $language,
            $this->publicVersion($gameKey),
        );
        $cached = $this->decodePayload($store->get($cacheKey));

        if ($cached !== null) {
            return $cached;
        }

        $payload = $resolver();
        $store->put(
            $cacheKey,
            json_encode($payload, JSON_THROW_ON_ERROR),
            now()->addSeconds((int) config('home.cards.pool_ttl_seconds', 600)),
        );

        return $payload;
    }

    public function publicGeneration(): int
    {
        return $this->currentVersion(self::PUBLIC_GENERATION_KEY);
    }

    public function invalidateForMutation(
        string $gameKey,
        ?int $currentOwnerId,
        ?string $currentVisibility,
        ?int $previousOwnerId = null,
        ?string $previousVisibility = null,
    ): void {
        $current = $this->normalizeVisibility($currentVisibility);
        $previous = $this->normalizeVisibility($previousVisibility);

        if ($current === GameContentService::VISIBILITY_PUBLIC || $previous === GameContentService::VISIBILITY_PUBLIC) {
            $this->bumpVersion($this->publicVersionKey($gameKey));
            $this->bumpVersion(self::PUBLIC_GENERATION_KEY);
        }

        if ($previousOwnerId) {
            $this->bumpVersion($this->privateVersionKey($gameKey, $previousOwnerId));
        }

        if ($currentOwnerId) {
            $this->bumpVersion($this->privateVersionKey($gameKey, $currentOwnerId));
        }
    }

    public function invalidateForSet(ContentSet $set, string $gameKey, ?string $previousVisibility = null, ?int $previousOwnerId = null): void
    {
        $this->invalidateForMutation(
            $gameKey,
            (int) $set->owner_id,
            (string) $set->visibility,
            $previousOwnerId ?? (int) $set->owner_id,
            $previousVisibility,
        );
    }

    private function rememberPayload(string $cacheKey, Closure $resolver): array
    {
        $store = $this->store();
        $cached = $this->decodePayload($store->get($cacheKey));

        if ($cached !== null) {
            return $cached;
        }

        $lockKey = $cacheKey.':lock';
        $lockSeconds = max(5, (int) config('games.hub_cache.lock_seconds', 10));

        return $store->lock($lockKey, $lockSeconds)->block(3, function () use ($store, $cacheKey, $resolver): array {
            $cached = $this->decodePayload($store->get($cacheKey));

            if ($cached !== null) {
                return $cached;
            }

            $payload = (array) $resolver();
            $store->put(
                $cacheKey,
                json_encode($payload, JSON_THROW_ON_ERROR),
                now()->addSeconds(max(60, (int) config('games.hub_cache.ttl_seconds', 1800))),
            );

            return $payload;
        });
    }

    private function publicVersion(string $gameKey): string
    {
        return $this->currentVersion($this->publicVersionKey($gameKey)).$this->bannedAccounts->cacheSuffix();
    }

    private function currentVersion(string $key): int
    {
        $store = $this->store();
        $value = $store->get($key);

        if (is_numeric($value) && (int) $value > 0) {
            return (int) $value;
        }

        $store->forever($key, 1);

        return 1;
    }

    private function bumpVersion(string $key): void
    {
        $store = $this->store();

        if (! is_numeric($store->get($key))) {
            $store->forever($key, 1);
        }

        $store->increment($key);
    }

    private function decodePayload(mixed $value): ?array
    {
        if (! is_string($value) || trim($value) === '') {
            return null;
        }

        try {
            $decoded = json_decode($value, true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }

        return is_array($decoded) ? $decoded : null;
    }

    private function filterHash(array $filters): string
    {
        $normalized = [
            'grade' => isset($filters['grade_id']) && $filters['grade_id'] !== null ? (int) $filters['grade_id'] : null,
            // Without its own key every Other page would be served the
            // unfiltered hub's cached rows (O-366).
            'grade_other' => ($filters['grade_other'] ?? false) === true,
            'subject' => isset($filters['subject_id']) && $filters['subject_id'] !== null ? (string) $filters['subject_id'] : null,
            'language' => isset($filters['language']) && $filters['language'] !== null ? (string) $filters['language'] : null,
        ];

        return md5(json_encode($normalized, JSON_THROW_ON_ERROR));
    }

    private function normalizeVisibility(?string $visibility): ?string
    {
        if ($visibility === null) {
            return null;
        }

        return $visibility === GameContentService::VISIBILITY_PUBLIC
            ? GameContentService::VISIBILITY_PUBLIC
            : GameContentService::VISIBILITY_PRIVATE;
    }

    private function publicVersionKey(string $gameKey): string
    {
        return sprintf('games:hub:%s:public:version', $gameKey);
    }

    private function privateVersionKey(string $gameKey, int $ownerId): string
    {
        return sprintf('games:hub:%s:private:user:%d:version', $gameKey, $ownerId);
    }

    private function store(): Repository
    {
        if ($this->resolvedStore instanceof Repository) {
            return $this->resolvedStore;
        }

        $configuredStore = (string) config('games.hub_cache.store', config('cache.default'));
        $storeName = $configuredStore;

        if ($configuredStore === 'redis') {
            $redisClient = (string) config('database.redis.client', 'phpredis');

            if ($redisClient === 'phpredis' && ! class_exists(\Redis::class)) {
                $defaultStore = (string) config('cache.default', 'database');
                $storeName = $defaultStore !== 'redis' ? $defaultStore : 'database';
            }
        }

        return $this->resolvedStore = Cache::store($storeName);
    }
}
