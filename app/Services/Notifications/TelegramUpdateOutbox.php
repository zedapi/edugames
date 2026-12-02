<?php

namespace App\Services\Notifications;

use App\Jobs\ProcessTelegramUpdateJob;
use App\Models\TelegramUpdate;
use Illuminate\Support\Facades\Bus;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Durable inbox for Telegram webhook updates: the row is committed before any
 * queue work, so an update accepted from Telegram is never lost when the queue
 * dispatch itself fails.
 */
class TelegramUpdateOutbox
{
    /**
     * @param  array<string, mixed>  $payload
     */
    public function record(string $updateId, array $payload): bool
    {
        return TelegramUpdate::query()->insertOrIgnore([
            'update_id' => $updateId,
            'state' => TelegramUpdate::STATE_RECEIVED,
            'payload' => TelegramUpdate::encodePayload($payload),
            'dispatch_attempts' => 0,
            'created_at' => now(),
            'updated_at' => now(),
        ]) === 1;
    }

    public function exists(string $updateId): bool
    {
        return TelegramUpdate::query()->where('update_id', $updateId)->exists();
    }

    /**
     * Atomically claims an unqueued (or lease-expired) update and dispatches it.
     */
    public function queue(string $updateId): bool
    {
        if (! $this->claim($updateId)) {
            return false;
        }

        $update = TelegramUpdate::query()->where('update_id', $updateId)->first();
        $payload = is_array($update?->payload) ? $update->payload : [];

        try {
            Bus::dispatch(new ProcessTelegramUpdateJob($updateId, $payload));
        } catch (Throwable $e) {
            $this->release($updateId);

            Log::warning('telegram.update.dispatch_failed', [
                'update_id' => $updateId,
                'exception' => $e::class,
            ]);

            return false;
        }

        return true;
    }

    /**
     * Re-dispatches updates that were accepted but never reliably queued.
     */
    public function recoverStale(int $limit): int
    {
        $this->abandonExhausted();

        $recovered = 0;

        TelegramUpdate::query()
            ->select('update_id')
            ->where(fn ($query) => $this->scopeClaimable($query))
            ->orderBy('id')
            ->limit($limit)
            ->pluck('update_id')
            ->each(function (string $updateId) use (&$recovered): void {
                if ($this->queue($updateId)) {
                    $recovered++;
                }
            });

        return $recovered;
    }

    /**
     * An update that burned through its dispatch budget is no longer claimable but
     * still reads `received`/`queued`, which is indistinguishable from a healthy
     * row. Move it to a terminal state so it is visible and alertable.
     */
    private function abandonExhausted(): void
    {
        $exhausted = TelegramUpdate::query()
            ->whereIn('state', [TelegramUpdate::STATE_RECEIVED, TelegramUpdate::STATE_QUEUED])
            ->where('dispatch_attempts', '>=', TelegramUpdate::MAX_DISPATCH_ATTEMPTS)
            ->pluck('update_id');

        if ($exhausted->isEmpty()) {
            return;
        }

        TelegramUpdate::query()
            ->whereIn('update_id', $exhausted)
            ->update([
                'state' => TelegramUpdate::STATE_ABANDONED,
                'result_code' => 'dispatch_attempts_exhausted',
                'payload' => null,
                'updated_at' => now(),
            ]);

        Log::error('telegram.update.abandoned', [
            'update_ids' => $exhausted->take(20)->all(),
            'count' => $exhausted->count(),
        ]);
    }

    private function claim(string $updateId): bool
    {
        $claimed = TelegramUpdate::query()
            ->where('update_id', $updateId)
            ->where(fn ($query) => $this->scopeClaimable($query))
            ->update([
                'state' => TelegramUpdate::STATE_QUEUED,
                'queued_at' => now(),
                'dispatch_attempts' => DB::raw('dispatch_attempts + 1'),
                'updated_at' => now(),
            ]);

        return (int) $claimed === 1;
    }

    private function release(string $updateId): void
    {
        TelegramUpdate::query()
            ->where('update_id', $updateId)
            ->where('state', TelegramUpdate::STATE_QUEUED)
            ->update([
                'state' => TelegramUpdate::STATE_RECEIVED,
                'queued_at' => null,
                'updated_at' => now(),
            ]);
    }

    private function scopeClaimable(mixed $query): mixed
    {
        return $query
            ->where('dispatch_attempts', '<', TelegramUpdate::MAX_DISPATCH_ATTEMPTS)
            ->where(function ($inner): void {
                $inner
                    ->where('state', TelegramUpdate::STATE_RECEIVED)
                    ->orWhere(function ($stale): void {
                        $stale
                            ->where('state', TelegramUpdate::STATE_QUEUED)
                            ->where('queued_at', '<=', now()->subSeconds(TelegramUpdate::DISPATCH_LEASE_SECONDS));
                    });
            });
    }
}
