<?php

namespace App\Console\Commands;

use App\Services\Search\SearchDocumentIndexer;
use Illuminate\Console\Command;
use Illuminate\Database\Eloquent\SoftDeletes;

class RebuildSearchIndexCommand extends Command
{
    protected $signature = 'search:rebuild {--chunk=500 : Source records processed per chunk}';

    protected $description = 'Rebuild denormalized global search documents without changing source data.';

    public function handle(SearchDocumentIndexer $indexer): int
    {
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

        $this->info("Search index rebuilt. Documents processed: {$count}");

        return self::SUCCESS;
    }
}
