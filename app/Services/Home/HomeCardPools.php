<?php

namespace App\Services\Home;

use App\Models\ContentSet;
use App\Services\Games\GameContentService;
use App\Services\Games\GameHubCacheService;
use App\Services\Games\OfficialSetImporter;
use Illuminate\Database\Eloquent\Builder;

class HomeCardPools
{
    public function __construct(private readonly GameHubCacheService $hubCache) {}

    /**
     * @return list<string>
     */
    public function offered(string $pool, string $language): array
    {
        $gameKey = (string) config('home.cards.pools.'.$pool.'.game', '');
        $sources = (array) config('home.cards.pools.'.$pool.'.sources.'.$language, []);

        if ($gameKey === '' || $sources === []) {
            return [];
        }

        return $this->hubCache->rememberHomeCardPool(
            $gameKey,
            $pool,
            $language,
            fn (): array => $this->query($gameKey, $language, $sources),
        );
    }

    /**
     * @return array<string, array<string, list<string>>>
     */
    public function missing(): array
    {
        $missing = [];

        foreach ((array) config('home.cards.pools', []) as $pool => $definition) {
            foreach ((array) $definition['sources'] as $language => $sources) {
                $offered = $this->offerable((string) $definition['game'], (string) $language, $sources)
                    ->get(['config'])
                    ->map(fn (ContentSet $set): string => (string) data_get($set->config, OfficialSetImporter::SOURCE_KEY))
                    ->all();
                $gone = array_values(array_diff($sources, $offered));

                if ($gone !== []) {
                    $missing[(string) $pool][(string) $language] = $gone;
                }
            }
        }

        return $missing;
    }

    /**
     * @param  array<int, string>  $sources
     * @return list<string>
     */
    private function query(string $gameKey, string $language, array $sources): array
    {
        return $this->offerable($gameKey, $language, $sources)
            ->orderBy('config->'.OfficialSetImporter::SOURCE_KEY)
            ->pluck('uuid')
            ->map(fn (mixed $uuid): string => (string) $uuid)
            ->values()
            ->all();
    }

    /**
     * @param  array<int, string>  $sources
     * @return Builder<ContentSet>
     */
    private function offerable(string $gameKey, string $language, array $sources): Builder
    {
        return ContentSet::query()
            ->where('owner_id', (int) config('edugames.official_sets.owner_id'))
            ->whereIn('config->'.OfficialSetImporter::SOURCE_KEY, $sources)
            ->where('type', GameContentService::SET_TYPE)
            ->where('status', 'published')
            ->where('visibility', GameContentService::VISIBILITY_PUBLIC)
            ->where('config->game_key', $gameKey)
            ->where('language', $language)
            ->where('items_count', '>=', (int) config('home.cards.pool_min_questions', 20))
            ->whereNotNull('uuid');
    }
}
