<?php

namespace App\Jobs;

use App\Models\ContentSet;
use App\Models\SavedItem;
use App\Support\BannedAccounts;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Bus\Dispatchable;
use Illuminate\Queue\InteractsWithQueue;

class RefreshAuthorSearchDocumentsJob implements ShouldQueue
{
    use Dispatchable;
    use InteractsWithQueue;
    use Queueable;

    public int $tries = 3;

    public function __construct(public readonly int $userId) {}

    public function handle(BannedAccounts $banned): void
    {
        $banned->forget();

        foreach ([ContentSet::class => 'owner_id', SavedItem::class => 'user_id'] as $modelClass => $ownerColumn) {
            $modelClass::query()
                ->select('id')
                ->where($ownerColumn, $this->userId)
                ->where('visibility', 'public')
                ->toBase()
                ->lazyById(500)
                ->each(static fn (object $row) => RefreshSearchDocumentJob::dispatch($modelClass, (int) $row->id));
        }
    }
}
