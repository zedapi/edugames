<?php

namespace App\Console\Commands;

use App\Models\AiSupportAttempt;
use App\Models\AiSupportSession;
use App\Services\Support\Ai\AiSupportAttemptRunner;
use App\Services\Support\Ai\AiSupportConfig;
use App\Services\Support\Ai\AiSupportOrchestrator;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class AiSupportSweepCommand extends Command
{
    protected $signature = 'ai-support:sweep';

    protected $description = 'Hand stuck AI support attempts and orphaned live sessions to staff after ai_support.max_wait_seconds.';

    public function handle(AiSupportAttemptRunner $runner, AiSupportOrchestrator $orchestrator): int
    {
        $cutoff = now()->subSeconds(AiSupportConfig::maxWaitSeconds());
        $attempts = 0;
        $sessions = 0;

        AiSupportAttempt::query()
            ->whereIn('status', [AiSupportAttempt::STATUS_QUEUED, AiSupportAttempt::STATUS_RUNNING])
            ->where('created_at', '<', $cutoff)
            ->orderBy('id')
            ->limit(500)
            ->pluck('id')
            ->each(function (int $id) use ($runner, &$attempts): void {
                try {
                    $runner->timedOut($id);
                    $attempts++;
                } catch (Throwable $exception) {
                    Log::error('ai_support.sweep_attempt_failed', ['attempt_id' => $id, 'error' => $exception::class]);
                }
            });

        AiSupportSession::query()
            ->where('state', AiSupportSession::STATE_AI_ACTIVE)
            ->whereNotNull('awaiting_ai_since')
            ->where('awaiting_ai_since', '<', $cutoff)
            ->orderBy('id')
            ->limit(500)
            ->pluck('ticket_id')
            ->each(function (int $ticketId) use ($orchestrator, &$sessions): void {
                try {
                    $orchestrator->handoff($ticketId, 'orphan_session');
                    $sessions++;
                } catch (Throwable $exception) {
                    Log::error('ai_support.sweep_session_failed', ['ticket_id' => $ticketId, 'error' => $exception::class]);
                }
            });

        $this->info(sprintf('ai_support.sweep attempts=%d sessions=%d', $attempts, $sessions));

        return self::SUCCESS;
    }
}
