<?php

namespace App\Console\Commands;

use App\Services\Games\GameContentService;
use Illuminate\Console\Command;

class PruneTemporaryMediaCommand extends Command
{
    protected $signature = 'media:prune-temporary {--hours=24 : Remove temporary media older than this many hours}';

    protected $description = 'Purge expired temporary uploaded media assets from storage and the database.';

    public function handle(GameContentService $games): int
    {
        $hours = max(1, (int) $this->option('hours'));
        $deleted = $games->pruneExpiredTemporaryMedia(now()->subHours($hours));

        $this->info("Purged {$deleted} temporary media assets.");

        return self::SUCCESS;
    }
}
