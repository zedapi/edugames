<?php

namespace App\Console\Commands;

use App\Models\ReadingProbeTranscript;
use App\Services\Speech\SpeechRetention;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Log;

class PruneReadingProbeTranscriptsCommand extends Command
{
    protected $signature = 'reading:prune-probe-transcripts
        {--apply : Delete the expired rows instead of only counting them}';

    protected $description = 'Delete stored reading transcripts older than speech.retention_days, floored at 30. The probe rows and their scores are never touched.';

    public function handle(): int
    {
        $days = SpeechRetention::days();
        $cutoff = now()->subDays($days);

        // A null created_at is swept too: NULL < cutoff is NULL, so the row would otherwise
        // be immortal, and a retention promise fails closed to deleting, never to keeping.
        $expired = ReadingProbeTranscript::query()->where(
            fn ($query) => $query->whereNull('created_at')->orWhere('created_at', '<', $cutoff)
        );

        if (! $this->option('apply')) {
            $this->info(sprintf('reading.transcript_prune_preview retention_days=%d transcripts=%d', $days, (clone $expired)->count()));

            return self::SUCCESS;
        }

        $removed = 0;

        $expired->chunkById(500, function ($chunk) use (&$removed): void {
            $removed += ReadingProbeTranscript::query()->whereKey($chunk->modelKeys())->delete();
        });

        Log::info('reading.transcripts_pruned', ['retention_days' => $days, 'transcripts' => $removed]);
        $this->info(sprintf('reading.transcripts_pruned retention_days=%d transcripts=%d', $days, $removed));

        return self::SUCCESS;
    }
}
