<?php

namespace App\Console\Commands;

use App\Jobs\RefreshSearchDocumentJob;
use App\Models\BlogPost;
use App\Models\SearchDocument;
use App\Models\VideoLesson;
use Illuminate\Console\Command;
use Illuminate\Database\Query\Builder;

class RefreshPublishedSearchDocumentsCommand extends Command
{
    private const SEARCHABLE_TYPES = [
        BlogPost::class => 'blog_post',
        VideoLesson::class => 'video_lesson',
    ];

    protected $signature = 'search:refresh-published';

    protected $description = 'Index scheduled posts and videos whose publication time has arrived.';

    public function handle(): int
    {
        $count = 0;

        foreach (self::SEARCHABLE_TYPES as $modelClass => $searchableType) {
            $key = (new $modelClass)->getQualifiedKeyName();
            $due = $modelClass::query()
                ->where('is_published', true)
                ->whereBetween('published_at', [now()->subDay(), now()])
                ->whereNotExists(fn (Builder $indexed) => $indexed->selectRaw('1')
                    ->from((new SearchDocument)->getTable())
                    ->where('searchable_type', $searchableType)
                    ->whereColumn('searchable_id', $key))
                ->pluck($key);

            foreach ($due as $modelId) {
                RefreshSearchDocumentJob::dispatch($modelClass, (int) $modelId);
                $count++;
            }
        }

        $this->info((string) $count);

        return self::SUCCESS;
    }
}
