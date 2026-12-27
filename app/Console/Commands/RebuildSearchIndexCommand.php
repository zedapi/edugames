<?php

namespace App\Console\Commands;

use App\Models\SearchDocument;
use App\Services\Search\SearchDocumentIndexer;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\SoftDeletes;

class RebuildSearchIndexCommand extends Command
{
    private const SEARCHABLE_TYPES = ['content_set', 'saved_item', 'blog_post', 'video_lesson', 'lesson', 'education_subject', 'online_quiz_subject', 'plan', 'library_book', 'static_game'];

    private const MIN_DRIFT_THRESHOLD = 5;

    /**
     * The one class this command still deletes wholesale, because it is no longer a
     * result of its own and nothing writes it any more. The refusal below and the prune
     * are two halves of one retirement: a release that makes this type indexable again
     * removes both, or the refusal turns into an order to delete the new documents.
     */
    private const RETIRED_TYPE = 'education_subject';

    protected $signature = 'search:rebuild {--chunk=500 : Source records processed per chunk} {--expect-deleted= : Expected wholesale deletion type}';

    protected $description = 'Rebuild denormalized global search documents without changing source data.';

    public function handle(SearchDocumentIndexer $indexer): int
    {
        $expectedDeletion = $this->option('expect-deleted');
        if ($expectedDeletion !== null && $expectedDeletion !== self::RETIRED_TYPE) {
            $this->error('Unsupported expected deletion type.');

            return self::FAILURE;
        }
        if (\App\Support\Localization::configuredOrigin() === '') {
            $this->error('No absolute app origin is configured; every cover image_url would be stored as null. Set APP_URL or APP_PUBLIC_URL.');

            return self::FAILURE;
        }
        // The retired subject documents are pruned wholesale below. That one-off deletion
        // is the owner-approved manual step in docs/search-rollout.md, so the nightly
        // schedule must not be the run that performs it: refuse before anything mutates
        // and let onFailure notify. Once the manual run has emptied the type, every
        // later run finds nothing to delete and proceeds.
        if ($expectedDeletion !== self::RETIRED_TYPE
            && SearchDocument::query()->where('searchable_type', self::RETIRED_TYPE)->exists()) {
            $this->error('Retired education_subject documents are still indexed. Run the approved prune once with --expect-deleted=education_subject.');

            return self::FAILURE;
        }
        $before = $this->keysByType();
        $chunk = max(50, min(2000, (int) $this->option('chunk')));
        $count = $indexer->indexStaticDocuments();

        foreach ($indexer->modelClasses() as $modelClass) {
            $query = $modelClass::query();
            if (in_array(SoftDeletes::class, class_uses_recursive($modelClass), true)) {
                $query->withTrashed();
            }

            $with = $indexer->eagerLoadsFor($modelClass);
            if ($with !== []) {
                $query->with($with);
            }

            $query
                ->orderBy('id')
                ->chunkById($chunk, function ($models) use ($indexer, &$count): void {
                    foreach ($models as $model) {
                        $indexer->indexModel($model);
                        $count++;
                    }
                });
        }

        SearchDocument::query()->where('searchable_type', self::RETIRED_TYPE)
            ->chunkById($chunk, function ($documents): void {
                foreach ($documents as $document) {
                    $document->delete();
                }
            });

        $this->info("Search index rebuilt. Documents processed: {$count}");

        $after = $this->keysByType();
        $types = array_unique([...self::SEARCHABLE_TYPES, ...array_keys($before), ...array_keys($after)]);
        sort($types);
        $drifted = false;
        foreach ($types as $type) {
            $oldKeys = $before[$type] ?? [];
            $newKeys = $after[$type] ?? [];
            $created = count(array_diff_key($newKeys, $oldKeys));
            $deleted = count(array_diff_key($oldKeys, $newKeys));
            $this->line("{$type}: created={$created} deleted={$deleted}");
            $unexpected = $created + ($type === $expectedDeletion ? 0 : $deleted);
            $threshold = max(self::MIN_DRIFT_THRESHOLD, (int) ceil(max(count($oldKeys), count($newKeys)) * 0.01));
            // The static documents are one row per enabled locale, so adding or retiring a
            // locale rewrites the whole class at once. Drift is not a signal there.
            if ($type !== 'static_game' && $unexpected > $threshold) {
                $drifted = true;
                $this->warn("{$type}: drift {$unexpected} exceeds {$threshold}");
            }
        }

        return $drifted ? self::FAILURE : self::SUCCESS;
    }

    private function keysByType(): array
    {
        $keys = [];
        foreach (SearchDocument::query()->select(['document_key', 'searchable_type'])->cursor() as $document) {
            $keys[(string) $document->searchable_type][(string) $document->document_key] = true;
        }

        return $keys;
    }
}
