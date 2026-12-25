<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Support\Facades\DB;

/**
 * @property int $id
 * @property int $notification_recipient_id
 * @property string $channel
 * @property string $state
 * @property int $attempts
 * @property array<string, mixed>|null $context
 * @property \Illuminate\Support\Carbon|null $next_retry_at
 * @property \Illuminate\Support\Carbon|null $processing_at
 * @property \Illuminate\Support\Carbon|null $queued_at
 * @property \Illuminate\Support\Carbon|null $sent_at
 * @property \Illuminate\Support\Carbon|null $failed_at
 * @property \Illuminate\Support\Carbon|null $suppressed_at
 */
class NotificationDeliveryAttempt extends Model
{
    public const CHANNEL_EMAIL = 'email';

    public const CHANNEL_TELEGRAM = 'telegram';

    public const CHANNEL_BROWSER_PUSH = 'browser_push';

    public const STATE_PENDING = 'pending';

    public const STATE_PROCESSING = 'processing';

    public const STATE_SENT = 'sent';

    public const STATE_FAILED = 'failed';

    public const STATE_SUPPRESSED = 'suppressed';

    /**
     * A worker that crashed or timed out leaves the attempt in `processing`
     * forever, so the claim is a lease: only attempts older than this window
     * may be taken over.
     */
    public const PROCESSING_LEASE_SECONDS = 900;

    public const MAX_ATTEMPTS = 5;

    protected $fillable = [
        'notification_recipient_id',
        'channel',
        'state',
        'attempts',
        'next_retry_at',
        'processing_at',
        'queued_at',
        'sent_at',
        'failed_at',
        'suppressed_at',
        'failure_code',
        'context',
    ];

    protected function casts(): array
    {
        return [
            'attempts' => 'integer',
            'next_retry_at' => 'datetime',
            'processing_at' => 'datetime',
            'queued_at' => 'datetime',
            'sent_at' => 'datetime',
            'failed_at' => 'datetime',
            'suppressed_at' => 'datetime',
            'context' => 'array',
        ];
    }

    public function recipient(): BelongsTo
    {
        return $this->belongsTo(NotificationRecipient::class, 'notification_recipient_id');
    }

    /**
     * Retryable attempts whose backoff has elapsed, plus attempts abandoned by a
     * dead worker. Shared by every channel so recovery rules cannot drift.
     */
    public function scopeClaimable(Builder $query): Builder
    {
        return $query
            ->where('attempts', '<', self::MAX_ATTEMPTS)
            ->where(function (Builder $inner): void {
                $inner
                    ->where(function (Builder $retryable): void {
                        $retryable
                            ->whereIn('state', [self::STATE_PENDING, self::STATE_FAILED])
                            ->where(function (Builder $window): void {
                                $window->whereNull('next_retry_at')->orWhere('next_retry_at', '<=', now());
                            });
                    })
                    ->orWhere(function (Builder $expired): void {
                        $expired
                            ->where('state', self::STATE_PROCESSING)
                            ->whereNotNull('processing_at')
                            ->where('processing_at', '<=', now()->subSeconds(self::PROCESSING_LEASE_SECONDS));
                    });
            });
    }

    /**
     * The attempt counter advances on claim, not on failure: a worker that is
     * killed (OOM or job timeout) never reaches markFailed(), so counting only
     * there let a crash-looping attempt be re-claimed forever once its lease
     * expired, without ever approaching MAX_ATTEMPTS.
     */
    public static function claim(int $id): bool
    {
        $claimed = static::query()
            ->whereKey($id)
            ->claimable()
            ->update([
                'state' => self::STATE_PROCESSING,
                'attempts' => DB::raw('attempts + 1'),
                'processing_at' => now(),
                'queued_at' => now(),
                'updated_at' => now(),
            ]);

        return (int) $claimed === 1;
    }

    public static function suppressUnclaimed(int $recipientId, string $channel, string $code): void
    {
        static::query()
            ->where('notification_recipient_id', $recipientId)
            ->where('channel', $channel)
            ->where(function (Builder $query): void {
                $query
                    ->whereIn('state', [self::STATE_PENDING, self::STATE_FAILED])
                    ->orWhere(function (Builder $stale): void {
                        // A `processing` row whose lease has expired is one the
                        // scheduler will claim again, so it strands exactly like a
                        // pending one; a live lease belongs to its worker.
                        $stale
                            ->where('state', self::STATE_PROCESSING)
                            ->whereNotNull('processing_at')
                            ->where('processing_at', '<=', now()->subSeconds(self::PROCESSING_LEASE_SECONDS));
                    });
            })
            ->update([
                'state' => self::STATE_SUPPRESSED,
                'suppressed_at' => now(),
                'failure_code' => $code,
                'next_retry_at' => null,
                'updated_at' => now(),
            ]);
    }

    /**
     * A send slot the warm-up ceiling refused is a wait, not a try. The claim counter is
     * rolled back with the state so a low daily limit cannot walk an attempt to
     * MAX_ATTEMPTS without a single delivery ever having been offered to the mail host.
     */
    public function releaseForBudget(int $retryAfterSeconds): void
    {
        $this->forceFill([
            'state' => self::STATE_PENDING,
            'attempts' => max(0, (int) $this->attempts - 1),
            'processing_at' => null,
            'next_retry_at' => now()->addSeconds(max(1, $retryAfterSeconds)),
        ])->save();
    }

    public function markSent(): void
    {
        $this->forceFill([
            'state' => self::STATE_SENT,
            'sent_at' => now(),
            'failed_at' => null,
            'failure_code' => null,
            'next_retry_at' => null,
            'updated_at' => now(),
        ])->save();
    }

    public function markSuppressed(string $code): void
    {
        $this->forceFill([
            'state' => self::STATE_SUPPRESSED,
            'suppressed_at' => now(),
            'failure_code' => $code,
            'next_retry_at' => null,
            'updated_at' => now(),
        ])->save();
    }

    /**
     * Transient failure. The attempt becomes terminal once the retry ceiling is
     * reached so the scheduler can never re-queue it forever.
     */
    public function markFailed(string $code, int $backoffSeconds): void
    {
        // Already counted by claim(); re-read so a concurrent claim is not lost.
        $attempts = (int) ($this->fresh()?->attempts ?? $this->attempts);

        if ($attempts >= self::MAX_ATTEMPTS) {
            $this->forceFill(['attempts' => $attempts])->markSuppressed($code);

            return;
        }

        $this->forceFill([
            'state' => self::STATE_FAILED,
            'attempts' => $attempts,
            'failed_at' => now(),
            'failure_code' => $code,
            'next_retry_at' => now()->addSeconds(max(1, $backoffSeconds)),
            'updated_at' => now(),
        ])->save();
    }
}
