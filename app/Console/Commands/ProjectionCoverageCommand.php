<?php

namespace App\Console\Commands;

use App\Models\ContentSet;
use App\Services\Games\GameContentService;
use App\Services\Games\Projection\CanonicalSetReader;
use App\Services\Games\Projection\ProjectionPolicy;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\Collection;

class ProjectionCoverageCommand extends Command
{
    private const CHUNK = 100;

    protected $signature = 'games:projection-coverage
        {--public-only : Only public sets}
        {--json : Print one JSON document instead of tables}';

    protected $description = 'Read-only: per source and target game, count the published sets the owner and a signed-in non-owner may play as that target, and the refusal reasons for the rest.';

    public function handle(GameContentService $games, CanonicalSetReader $reader, ProjectionPolicy $policy): int
    {
        $gameKeys = array_map('strval', array_keys((array) config('games.supported_games', [])));
        $matrix = $this->emptyMatrix($gameKeys);
        $scanned = 0;

        ContentSet::query()
            ->where('type', GameContentService::SET_TYPE)
            ->where('status', 'published')
            ->when($this->option('public-only'), fn ($query) => $query->where('visibility', GameContentService::VISIBILITY_PUBLIC))
            ->with([
                'items.options' => fn ($query) => $query->orderBy('sort_order'),
                'items.options.media',
                'items.media',
            ])
            ->chunkById(self::CHUNK, function (Collection $sets) use ($games, $reader, $policy, $gameKeys, &$matrix, &$scanned): void {
                foreach ($sets as $set) {
                    $scanned++;
                    $source = $games->normalizeGameKey((string) data_get($set->config, 'game_key'));
                    $canonical = null;

                    foreach ($gameKeys as $target) {
                        $cell = &$matrix[$source][$target];
                        $cell['sets']++;

                        if ($games->supportsGame($set, $target)) {
                            $cell['owner_allowed']++;
                            $cell['non_owner_allowed']++;
                            unset($cell);

                            continue;
                        }

                        $canonical ??= $reader->read($set);

                        foreach (['owner' => true, 'non_owner' => false] as $viewer => $ownsSet) {
                            $eligibility = $policy->eligibility($canonical, $target, $ownsSet);

                            if ($eligibility->allowed) {
                                $cell[$viewer.'_allowed']++;
                            } else {
                                $reason = (string) $eligibility->reason;
                                $cell[$viewer.'_denied'][$reason] = ($cell[$viewer.'_denied'][$reason] ?? 0) + 1;
                            }
                        }

                        unset($cell);
                    }

                    $set->unsetRelation('items');
                }
            });

        $summary = [
            'scanned' => $scanned,
            'public_only' => (bool) $this->option('public-only'),
            'owner_allowed_cross_game' => $this->crossGameTotal($matrix, 'owner_allowed'),
            'non_owner_allowed_cross_game' => $this->crossGameTotal($matrix, 'non_owner_allowed'),
        ];

        if ($this->option('json')) {
            $this->line((string) json_encode(['summary' => $summary, 'matrix' => $matrix], JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));

            return self::SUCCESS;
        }

        $this->table(['metric', 'value'], collect($summary)->map(fn (int|bool $value, string $key): array => [$key, is_bool($value) ? ($value ? 'yes' : 'no') : $value])->values()->all());

        $this->line('Cell: owner allowed / non-owner allowed / sets');
        $this->table(
            ['source \\ target', ...$gameKeys],
            array_map(fn (string $source): array => [
                $source,
                ...array_map(
                    fn (string $target): string => $matrix[$source][$target]['owner_allowed'].' / '.$matrix[$source][$target]['non_owner_allowed'].' / '.$matrix[$source][$target]['sets'],
                    $gameKeys,
                ),
            ], $gameKeys),
        );

        $rows = [];

        foreach ($matrix as $source => $targets) {
            foreach ($targets as $target => $cell) {
                foreach (['owner', 'non_owner'] as $viewer) {
                    foreach ($cell[$viewer.'_denied'] as $reason => $count) {
                        $rows[] = [$source, $target, $viewer, $reason, $count];
                    }
                }
            }
        }

        if ($rows !== []) {
            $this->table(['source', 'target', 'viewer', 'reason', 'sets'], $rows);
        }

        return self::SUCCESS;
    }

    /**
     * @param  list<string>  $gameKeys
     * @return array<string, array<string, array{sets: int, owner_allowed: int, non_owner_allowed: int, owner_denied: array<string, int>, non_owner_denied: array<string, int>}>>
     */
    private function emptyMatrix(array $gameKeys): array
    {
        $cell = ['sets' => 0, 'owner_allowed' => 0, 'non_owner_allowed' => 0, 'owner_denied' => [], 'non_owner_denied' => []];

        return array_fill_keys($gameKeys, array_fill_keys($gameKeys, $cell));
    }

    /**
     * @param  array<string, array<string, array<string, mixed>>>  $matrix
     */
    private function crossGameTotal(array $matrix, string $field): int
    {
        $total = 0;

        foreach ($matrix as $source => $targets) {
            foreach ($targets as $target => $cell) {
                if ($source !== $target) {
                    $total += (int) $cell[$field];
                }
            }
        }

        return $total;
    }
}
