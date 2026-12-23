<?php

namespace App\Jobs;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Log;
use RuntimeException;
use Throwable;

class DeleteSpeechRecording implements ShouldQueue
{
    use Queueable;

    public int $tries = 6;

    public int $timeout = 30;

    /** @var array<int, int> */
    public array $backoff = [60, 300, 1800, 7200, 21600];

    public function __construct(
        public readonly string $requestId,
    ) {}

    public static function configured(): bool
    {
        return trim((string) config('speech.key')) !== ''
            && trim((string) config('speech.records_url')) !== '';
    }

    public function handle(): void
    {
        if (! self::configured()) {
            $this->fail(new RuntimeException('speech_record_delete_unconfigured'));

            return;
        }

        $status = Http::withToken(trim((string) config('speech.key')))
            ->connectTimeout(3)
            ->timeout(10)
            ->delete(rtrim(trim((string) config('speech.records_url')), '/').'/'.$this->requestId)
            ->status();

        // Only 204 counts: a service without the route answers 404 and has deleted nothing.
        if ($status !== 204) {
            throw new RuntimeException('speech_record_delete_refused', $status);
        }
    }

    public function failed(?Throwable $exception): void
    {
        Log::error('speech.record_delete_failed', [
            'request_id' => $this->requestId,
            'reason' => $exception === null ? null : $exception::class,
            'status' => $exception?->getCode(),
        ]);
    }
}
