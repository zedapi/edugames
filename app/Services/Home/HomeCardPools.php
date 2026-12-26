<?php

namespace App\Services\Home;

use App\Models\ContentSet;
use App\Services\Games\GameContentService;
use App\Services\Games\GameHubCacheService;
use App\Services\Games\OfficialSetImporter;
use App\Support\MediaAssetUrl;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

/**
 * @phpstan-type OfferedSet array{uuid: string, title: string, image: array{src: string, srcset: string, width: int, height: int}|null}
 */
class HomeCardPools
{
    private const STORED_GAMES = ['tug_of_war', 'true_false', 'odd_one_out', 'jeopardy'];

    private const CACHE_POOL = 'sets';

    private const DEFAULT_WIDTH = 1280;

    private const DEFAULT_HEIGHT = 720;

    public function __construct(private readonly GameHubCacheService $hubCache) {}

    /**
     * @return array<string, OfferedSet>
     */
    public function offered(string $language): array
    {
        $offered = [];

        foreach (self::STORED_GAMES as $game) {
            $identifiers = $this->identifiers($game, $language);

            if ($identifiers === []) {
                continue;
            }

            $offered += $this->hubCache->rememberHomeCardPool(
                $game,
                $this->cachePool($identifiers),
                $language,
                fn (): array => $this->query($game, $language, $identifiers),
            );
        }

        return $offered;
    }

    /**
     * @return array<string, array<string, list<string>>>
     */
    public function missing(): array
    {
        $missing = [];

        foreach ((array) config('home.cards.pools', []) as $game => $topics) {
            foreach ((array) $topics as $topic => $languages) {
                foreach ((array) $languages as $language => $identifiers) {
                    $offered = [];

                    foreach (self::STORED_GAMES as $stored) {
                        $wanted = array_values(array_intersect($identifiers, $this->identifiers($stored, (string) $language)));

                        if ($wanted !== []) {
                            $offered += $this->query($stored, (string) $language, $wanted);
                        }
                    }

                    $gone = array_values(array_diff($identifiers, array_keys($offered)));

                    if ($gone !== []) {
                        $missing[$game.'_'.$topic][(string) $language] = $gone;
                    }
                }
            }
        }

        return $missing;
    }

    /**
     * @param  list<string>  $identifiers
     */
    private function cachePool(array $identifiers): string
    {
        $asked = json_encode([config('home.cards.pool_min_questions', 10), $identifiers], JSON_THROW_ON_ERROR);

        return self::CACHE_POOL.'-'.substr(hash('sha256', $asked), 0, 12);
    }

    /**
     * @return list<string>
     */
    private function identifiers(string $game, string $language): array
    {
        $identifiers = [];

        foreach ((array) config('home.cards.pools.'.$game, []) as $languages) {
            array_push($identifiers, ...array_values((array) ($languages[$language] ?? [])));
        }

        return $identifiers;
    }

    /**
     * @param  list<string>  $identifiers
     * @return array<string, OfferedSet>
     */
    private function query(string $gameKey, string $language, array $identifiers): array
    {
        $sets = $this->offerable($gameKey, $language, $identifiers)
            ->with('coverMedia')
            ->orderBy('id')
            ->get(['id', 'uuid', 'title', 'config', 'cover_media_id']);
        $offered = [];

        foreach ($sets as $set) {
            $record = [
                'uuid' => (string) $set->uuid,
                'title' => (string) $set->title,
                'image' => $this->image($set, $language),
            ];

            foreach ([(string) $set->uuid, (string) data_get($set->config, OfficialSetImporter::SOURCE_KEY)] as $identifier) {
                if (in_array($identifier, $identifiers, true)) {
                    $offered[$identifier] = $record;
                }
            }
        }

        return $offered;
    }

    /**
     * @return array{src: string, srcset: string, width: int, height: int}|null
     */
    private function image(ContentSet $set, string $language): ?array
    {
        $cover = $set->coverMedia;
        $src = MediaAssetUrl::imageVariant($cover, 'small', $language);

        if ($cover === null || $src === null) {
            return null;
        }

        [$width, $height] = MediaAssetUrl::dimensions($cover) ?? [self::DEFAULT_WIDTH, self::DEFAULT_HEIGHT];

        return [
            'src' => $src,
            'srcset' => MediaAssetUrl::srcset($cover) ?? '',
            'width' => $width,
            'height' => $height,
        ];
    }

    /**
     * @param  list<string>  $identifiers
     * @return Builder<ContentSet>
     */
    private function offerable(string $gameKey, string $language, array $identifiers): Builder
    {
        $uuids = array_values(array_filter($identifiers, fn (string $identifier): bool => Str::isUuid($identifier)));
        $sources = array_values(array_diff($identifiers, $uuids));

        return ContentSet::query()
            ->where('owner_id', (int) config('edugames.official_sets.owner_id'))
            ->where(function (Builder $query) use ($sources, $uuids): void {
                if ($sources !== []) {
                    $query->orWhereIn('config->'.OfficialSetImporter::SOURCE_KEY, $sources);
                }

                if ($uuids !== []) {
                    $query->orWhereIn('uuid', $uuids);
                }
            })
            ->where('type', GameContentService::SET_TYPE)
            ->where('status', 'published')
            ->publiclyVisible()
            ->where('config->game_key', $gameKey)
            ->where('language', $language)
            ->where('items_count', '>=', (int) config('home.cards.pool_min_questions', 10))
            ->whereNotNull('uuid');
    }
}
