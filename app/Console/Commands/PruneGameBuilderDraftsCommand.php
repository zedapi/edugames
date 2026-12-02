<?php

namespace App\Console\Commands;

use App\Services\Games\GameBuilderDraftService;
use Illuminate\Console\Command;

class PruneGameBuilderDraftsCommand extends Command
{
    protected $signature = 'games:prune-drafts {--days=14 : Remove builder drafts not updated within this many days}';

    protected $description = 'Purge stale game builder autosave drafts so the table stays bounded.';

    public function handle(GameBuilderDraftService $drafts): int
    {
        $days = max(1, (int) $this->option('days'));
        $deleted = $drafts->purgeExpired(now()->subDays($days));

        $this->info("Purged {$deleted} stale game builder drafts.");

        return self::SUCCESS;
    }
}
