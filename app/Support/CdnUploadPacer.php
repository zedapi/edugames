<?php

namespace App\Support;

use Closure;

/**
 * Keeps a bulk upload under the CDN's per-user rate limit.
 *
 * CdnMediaClient retries 503 and network errors only, and discards Retry-After,
 * so a 429 surfaces as an unrecoverable cdn_media_upload_failed and ends the run.
 * A migration that pushes hundreds of images owned by a handful of accounts has to
 * stay under the limit on its own rather than discover it.
 */
final class CdnUploadPacer
{
    private const WINDOW_SECONDS = 60;

    /** @var array<int, list<float>> */
    private array $sent = [];

    public function __construct(
        private readonly int $perUserPerMinute,
        private readonly ?Closure $sleeper = null,
    ) {}

    public static function fromConfig(?int $override = null): self
    {
        $limit = $override ?? (int) config('edugames.media.cdn.uploads_per_minute', 30);

        return new self($limit);
    }

    public function disabled(): bool
    {
        return $this->perUserPerMinute <= 0;
    }

    /**
     * Blocks until the owner has room inside the window, then records the send.
     * Returns the seconds waited so a caller can report the pause.
     */
    public function await(int $ownerId): float
    {
        if ($this->disabled()) {
            return 0.0;
        }

        $waited = 0.0;
        $now = $this->now();
        $this->sent[$ownerId] = $this->within($ownerId, $now);

        if (count($this->sent[$ownerId]) >= $this->perUserPerMinute) {
            $oldest = $this->sent[$ownerId][0];
            $waited = max(0.0, $oldest + self::WINDOW_SECONDS - $now);

            if ($waited > 0.0) {
                $this->sleep($waited);
                $now = $this->now();
                $this->sent[$ownerId] = $this->within($ownerId, $now);
            }
        }

        $this->sent[$ownerId][] = $now;

        return $waited;
    }

    /**
     * @return list<float>
     */
    private function within(int $ownerId, float $now): array
    {
        $cutoff = $now - self::WINDOW_SECONDS;

        return array_values(array_filter(
            $this->sent[$ownerId] ?? [],
            static fn (float $at): bool => $at > $cutoff,
        ));
    }

    private function now(): float
    {
        return microtime(true);
    }

    private function sleep(float $seconds): void
    {
        if ($this->sleeper instanceof Closure) {
            ($this->sleeper)($seconds);

            return;
        }

        usleep((int) ceil($seconds * 1_000_000));
    }
}
