<?php

namespace App\Console\Commands;

use App\Jobs\RefreshSearchDocumentJob;
use App\Models\ContentSet;
use App\Services\Games\GameContentService;
use App\Services\Games\GameHubCacheService;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Mirrors visibilityForItemCount(), the authoritative save gate: a public game
 * set must hold at least its game's own floor (grouping counts elements
 * only), and an under-threshold public set is demoted to private. The command
 * never publishes a private set — publishing stays the owner's save-time action.
 */
final class ApplyGameVisibilityRuleCommand extends Command
{
    protected $signature = 'games:apply-visibility-rule
        {--threshold= : Minimum questions a public set must hold; defaults to the set\'s own game floor}
        {--apply : Persist the visibility changes}';

    protected $description = 'Demote public game sets holding fewer questions than the save gate allows; never publishes a private set';

    public function handle(GameHubCacheService $hubCache, GameContentService $games): int
    {
        try {
            $threshold = $this->option('threshold') !== null && $this->option('threshold') !== ''
                ? max(0, (int) $this->option('threshold'))
                : null;

            $element = GameContentService::ITEM_GROUPING_ELEMENT;

            $sets = DB::table('content_sets as cs')
                ->leftJoin(
                    DB::raw("(select set_id, count(*) as item_count, sum(case when type = '{$element}' then 1 else 0 end) as element_count from content_items group by set_id) as ci"),
                    'cs.id',
                    '=',
                    'ci.set_id',
                )
                ->where('cs.type', GameContentService::SET_TYPE)
                ->where('cs.visibility', GameContentService::VISIBILITY_PUBLIC)
                ->whereNull('cs.deleted_at')
                ->get([
                    'cs.id',
                    'cs.owner_id',
                    'cs.config',
                    DB::raw('coalesce(ci.item_count, 0) as item_count'),
                    DB::raw('coalesce(ci.element_count, 0) as element_count'),
                ]);

            $shouldBePrivate = [];
            $invalidations = [];
            $onlineInvalidations = [];

            foreach ($sets as $set) {
                $config = json_decode((string) ($set->config ?? ''), true);
                $gameKey = is_array($config) ? (string) ($config['game_key'] ?? '') : '';
                $count = $gameKey === GameContentService::GAME_GROUPING
                    ? (int) $set->element_count
                    : (int) $set->item_count;

                if ($count < ($threshold ?? $games->publicMinItems($gameKey))) {
                    $shouldBePrivate[] = (int) $set->id;
                    $invalidations[$gameKey.'|'.(int) $set->owner_id] = [$gameKey, (int) $set->owner_id];
                    $onlineInvalidations[(int) $set->id] = [(int) $set->id, (int) $set->owner_id];
                }
            }

            $this->components->info($this->option('apply') ? 'APPLIED' : 'PREVIEW');
            $this->table(['Metric', 'Value'], [
                ['Public game sets', $sets->count()],
                [$threshold === null ? 'Under each game\'s own floor, demoting -> private' : "Under the gate (< {$threshold}), demoting -> private", count($shouldBePrivate)],
            ]);

            if (! (bool) $this->option('apply')) {
                return self::SUCCESS;
            }

            DB::transaction(function () use ($shouldBePrivate): void {
                foreach (array_chunk($shouldBePrivate, 1000) as $chunk) {
                    DB::table('content_sets')->whereIn('id', $chunk)
                        ->update(['visibility' => GameContentService::VISIBILITY_PRIVATE, 'updated_at' => now()]);
                }
            });

            foreach ($invalidations as [$gameKey, $ownerId]) {
                $hubCache->invalidateForMutation(
                    $gameKey,
                    $ownerId,
                    GameContentService::VISIBILITY_PRIVATE,
                    $ownerId,
                    GameContentService::VISIBILITY_PUBLIC,
                );
            }

            // Per set, not per owner: the online-game question bundle is keyed by
            // set id, so an owner-wide flush would clear the catalog and leave the
            // demoted set's question text serving a public room for the TTL.
            foreach ($onlineInvalidations as [$setId, $ownerId]) {
                $games->invalidateOnlineGameCaches($ownerId, $setId);
            }

            $this->refreshSearchDocuments($shouldBePrivate);

            $this->components->info('Visibility rule applied.');
            $this->components->info('Queued search refresh for '.count($shouldBePrivate).' set(s).');

            return self::SUCCESS;
        } catch (Throwable $exception) {
            report($exception);
            $this->components->error($exception->getMessage());

            return self::FAILURE;
        }
    }

    /**
     * The bulk update above runs through the query builder, so no Eloquent event
     * fires and the search index keeps the old visibility (a set flipped to
     * private would stay listed until the nightly rebuild). Refresh it here.
     * RefreshSearchDocumentJob is unique per set, so this is idempotent.
     *
     * @param  list<int>  $setIds
     */
    private function refreshSearchDocuments(array $setIds): void
    {
        foreach (array_chunk($setIds, 500) as $chunk) {
            foreach ($chunk as $setId) {
                RefreshSearchDocumentJob::dispatch(ContentSet::class, $setId)->afterCommit();
            }
        }
    }
}
