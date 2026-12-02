<?php

namespace App\Console\Commands;

use App\Models\AiSupportAttempt;
use App\Models\AiSupportKnowledgeSnapshot;
use App\Models\AiSupportRun;
use App\Services\Support\Ai\AiSupportConfig;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PruneAiSupportLogsCommand extends Command
{
    protected $signature = 'ai-support:prune
        {--apply : Delete the expired rows instead of only counting them}';

    protected $description = 'D-05: delete AI support logs (runs, attempts, daily usage, unused knowledge snapshots) older than ai_support.retention_days, floored at 30. Ticket messages and sessions are never touched.';

    public function handle(): int
    {
        $days = AiSupportConfig::retentionDays();
        $cutoff = now()->subDays($days);
        $pointed = DB::table('ai_support_knowledge_pointer')->where('id', 1)->value('snapshot_id');

        $runs = AiSupportRun::query()->where('created_at', '<', $cutoff);
        $attempts = AiSupportAttempt::query()
            ->where('created_at', '<', $cutoff)
            ->whereIn('status', [AiSupportAttempt::STATUS_COMPLETED, AiSupportAttempt::STATUS_SUPERSEDED, AiSupportAttempt::STATUS_FAILED]);
        $usage = DB::table('ai_support_daily_usage')->where('day', '<', $cutoff->toDateString());
        $snapshots = AiSupportKnowledgeSnapshot::query()
            ->where('created_at', '<', $cutoff)
            ->when($pointed !== null, fn ($query) => $query->where('id', '!=', $pointed));

        if (! $this->option('apply')) {
            $this->info(sprintf(
                'ai_support.prune_preview retention_days=%d runs=%d attempts=%d usage_days=%d snapshots=%d',
                $days,
                (clone $runs)->count(),
                (clone $attempts)->count(),
                (clone $usage)->count(),
                (clone $snapshots)->count(),
            ));

            return self::SUCCESS;
        }

        $removed = ['runs' => 0, 'attempts' => 0, 'usage_days' => 0, 'snapshots' => 0];

        $runs->chunkById(500, function ($chunk) use (&$removed): void {
            $removed['runs'] += AiSupportRun::query()->whereKey($chunk->modelKeys())->delete();
        });

        $attempts->chunkById(500, function ($chunk) use (&$removed): void {
            $removed['attempts'] += AiSupportAttempt::query()->whereKey($chunk->modelKeys())->delete();
        });

        $removed['usage_days'] = $usage->delete();

        $snapshots->chunkById(100, function ($chunk) use (&$removed): void {
            $removed['snapshots'] += AiSupportKnowledgeSnapshot::query()->whereKey($chunk->modelKeys())->delete();
        });

        Log::info('ai_support.pruned', ['retention_days' => $days, ...$removed]);
        $this->info(sprintf('ai_support.pruned retention_days=%d runs=%d attempts=%d usage_days=%d snapshots=%d', $days, ...array_values($removed)));

        return self::SUCCESS;
    }
}
