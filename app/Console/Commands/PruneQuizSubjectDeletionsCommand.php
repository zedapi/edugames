<?php

namespace App\Console\Commands;

use App\Services\Games\GameSetQuota;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class PruneQuizSubjectDeletionsCommand extends Command
{
    private const CHUNK = 1000;

    private const MAX_CHUNKS = 2000;

    protected $signature = 'games:prune-quiz-subject-deletions {--chunk=1000}';

    protected $description = 'Drop deleted quiz-subject tombstones older than their retention window.';

    public function handle(GameSetQuota $quota): int
    {
        $days = $quota->tombstoneRetentionDays();
        $cutoff = now()->subDays($days);
        $chunk = max(1, min(5000, (int) ($this->option('chunk') ?: self::CHUNK)));

        $removed = 0;
        $chunks = 0;

        do {
            $ids = DB::table('online_quiz_subject_deletions')
                ->where('subject_created_at', '<', $cutoff)
                ->orderBy('id')
                ->limit($chunk)
                ->pluck('id');

            if ($ids->isEmpty()) {
                break;
            }

            $removed += DB::table('online_quiz_subject_deletions')->whereIn('id', $ids)->delete();
            $chunks++;
        } while ($chunks < self::MAX_CHUNKS);

        if ($chunks >= self::MAX_CHUNKS) {
            Log::warning('games.quiz_subject_deletions_prune_capped', ['retention_days' => $days, 'removed' => $removed]);
        }

        Log::info('games.quiz_subject_deletions_pruned', ['retention_days' => $days, 'removed' => $removed]);
        $this->info(sprintf('games.quiz_subject_deletions_pruned retention_days=%d removed=%d', $days, $removed));

        return self::SUCCESS;
    }
}
