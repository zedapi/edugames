<?php

namespace App\Services\Live;

use GuzzleHttp\Promise\PromiseInterface;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use SensitiveParameter;

final class LiveSignedCall
{
    public const CONTROL_LABEL = 'live-control:v2';

    public const GAME_LABEL = 'live-game:v2';

    private const SECRET_MIN_LENGTH = 32;

    private function __construct(
        #[SensitiveParameter] private readonly string $key,
        private readonly string $method,
        private readonly string $path,
        #[SensitiveParameter] private readonly string $body,
        private readonly string $time,
        private readonly string $nonce,
    ) {}

    /**
     * @param  array<string, mixed>|null  $payload
     */
    public static function make(string $label, string $method, string $path, #[SensitiveParameter] ?array $payload = null): ?self
    {
        $secret = self::secret();

        return $secret === '' ? null : new self(
            hash_hmac('sha256', $label, $secret, true),
            $method,
            $path,
            $payload === null ? '' : json_encode($payload, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES),
            (string) now()->getTimestampMs(),
            bin2hex(random_bytes(16)),
        );
    }

    public static function secret(): string
    {
        $secret = trim((string) config('live.secret', ''));

        return strlen($secret) >= self::SECRET_MIN_LENGTH ? $secret : '';
    }

    public function send(PendingRequest $request, string $base, float $seconds): Response|PromiseInterface
    {
        $request
            ->withHeaders([
                'X-Live-Time' => $this->time,
                'X-Live-Nonce' => $this->nonce,
                'X-Live-Signature' => $this->sign(['req', $this->method, $this->path, $this->time, $this->nonce, hash('sha256', $this->body)]),
            ])
            ->withOptions(['proxy' => ''])
            ->withoutRedirecting()
            ->connectTimeout($seconds)
            ->timeout($seconds);

        if ($this->body !== '') {
            $request->withBody($this->body, 'application/json');
        }

        return $request->send($this->method, $base.$this->path);
    }

    public function accept(mixed $reply): ?Response
    {
        if (! $reply instanceof Response) {
            return null;
        }

        $expected = $this->sign(['res', (string) $reply->status(), $this->nonce, hash('sha256', $reply->body())]);

        return hash_equals($expected, $reply->header('X-Live-Signature')) ? $reply : null;
    }

    /**
     * @param  list<string>  $parts
     */
    private function sign(array $parts): string
    {
        return hash_hmac('sha256', implode("\n", $parts), $this->key);
    }
}
