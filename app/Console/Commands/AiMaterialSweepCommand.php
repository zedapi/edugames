<?php

namespace App\Console\Commands;

use App\Models\AiMaterialAttempt;
use App\Services\Materials\AiGenerationConfig;
use App\Services\Materials\AiMaterialAttemptRunner;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;
use Throwable;

class AiMaterialSweepCommand extends Command
{
    protected $signature = 'ai-materials:sweep';

    protected $description = 'Fail and refund AI material generation attempts still unresolved after ai_generation.max_wait_seconds.';

    public function handle(AiMaterialAttemptRunner $runner): int
    {
        $cutoff = now()->subSeconds(AiGenerationConfig::maxWaitSeconds());
        $swept = 0;

        // Age-based and over both non-terminal statuses: a lease-only sweep would leave a
        // queued row that no worker ever claimed unresolved forever.
        AiMaterialAttempt::query()
            ->whereIn('status', AiMaterialAttempt::IN_FLIGHT_STATUSES)
            ->where('created_at', '<', $cutoff)
            ->limit(500)
            ->get(['id', 'public_id', 'user_id'])
            ->each(function (AiMaterialAttempt $attempt) use ($runner, &$swept): void {
                try {
                    $runner->timedOut((int) $attempt->getKey());
                    $swept++;

                    Log::info('materials.ai.attempt_swept', [
                        'attempt_id' => $attempt->public_id,
                        'user_id' => $attempt->user_id,
                    ]);
                } catch (Throwable $exception) {
                    Log::error('materials.ai.sweep_failed', ['attempt_id' => $attempt->public_id, 'error' => $exception::class]);
                }
            });

        $released = $this->releaseTerminalSlots();

        $this->info(sprintf('materials.ai.sweep attempts=%d released=%d', $swept, $released));

        return self::SUCCESS;
    }

    /**
     * In-flight is read from `status` and enforced by `in_flight_owner`; both terminal
     * writers clear the column, and this pass is what makes that an invariant rather than
     * a convention, because a terminal row still holding it locks its teacher out.
     */
    private function releaseTerminalSlots(): int
    {
        $stale = AiMaterialAttempt::query()
            ->whereIn('status', AiMaterialAttempt::TERMINAL_STATUSES)
            ->whereNotNull('in_flight_owner')
            ->limit(500)
            ->get(['id', 'public_id', 'user_id']);

        if ($stale->isEmpty()) {
            return 0;
        }

        AiMaterialAttempt::query()
            ->whereKey($stale->modelKeys())
            ->update(['in_flight_owner' => null, 'updated_at' => now()]);

        $stale->each(function (AiMaterialAttempt $attempt): void {
            Log::warning('materials.ai.in_flight_slot_released', [
                'attempt_id' => $attempt->public_id,
                'user_id' => $attempt->user_id,
            ]);
        });

        return $stale->count();
    }
}
