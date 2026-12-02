<?php

namespace App\Console\Commands;

use App\Models\AiMaterialAttempt;
use App\Services\Materials\AiGenerationConfig;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PruneAiMaterialAttemptsCommand extends Command
{
    protected $signature = 'ai-materials:prune
        {--apply : Delete the expired rows instead of only counting them}';

    protected $description = 'Delete terminal AI material generation attempts older than ai_generation.retention_days (O-273). Saved materials are never touched.';

    public function handle(): int
    {
        $days = AiGenerationConfig::retentionDays();
        $cutoff = now()->subDays($days);

        $attempts = AiMaterialAttempt::query()
            ->where('created_at', '<', $cutoff)
            ->whereIn('status', AiMaterialAttempt::TERMINAL_STATUSES);

        if (! $this->option('apply')) {
            $this->info(sprintf(
                'materials.ai.prune_preview retention_days=%d attempts=%d',
                $days,
                (clone $attempts)->count(),
            ));

            return self::SUCCESS;
        }

        $removed = 0;

        $attempts->chunkById(500, function ($chunk) use (&$removed): void {
            $removed += AiMaterialAttempt::query()->whereKey($chunk->modelKeys())->delete();
        });

        Log::info('materials.ai.pruned', ['retention_days' => $days, 'attempts' => $removed]);
        $this->info(sprintf('materials.ai.pruned retention_days=%d attempts=%d', $days, $removed));

        return self::SUCCESS;
    }
}
