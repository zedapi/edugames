<?php

namespace App\Jobs;

use App\Services\Search\SearchDocumentIndexer;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldBeUniqueUntilProcessing;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;
use Illuminate\Queue\SerializesModels;

class RefreshSearchDocumentJob implements ShouldBeUniqueUntilProcessing, ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;
    use SerializesModels;

    public int $tries = 2;

    public int $uniqueFor = 300;

    public function __construct(
        public readonly string $modelClass,
        public readonly int $modelId,
        public readonly bool $delete = false,
    ) {}

    public function uniqueId(): string
    {
        return 'search-document:'.$this->modelClass.':'.$this->modelId.':'.($this->delete ? 'delete' : 'sync');
    }

    public function handle(SearchDocumentIndexer $indexer): void
    {
        if ($this->delete) {
            $indexer->deleteModelDocument($this->modelClass, $this->modelId);

            return;
        }

        if (! is_subclass_of($this->modelClass, Model::class)) {
            return;
        }

        /** @var class-string<Model> $modelClass */
        $modelClass = $this->modelClass;
        $query = $modelClass::query();
        if (in_array(SoftDeletes::class, class_uses_recursive($modelClass), true)) {
            $query->withTrashed();
        }

        $model = $query->find($this->modelId);

        if (! $model instanceof Model) {
            $indexer->deleteModelDocument($this->modelClass, $this->modelId);

            return;
        }

        $indexer->indexModel($model);
    }
}
