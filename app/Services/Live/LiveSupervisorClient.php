<?php

namespace App\Services\Live;

use App\Models\LiveSession;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

class LiveSupervisorClient
{
    public const SECRET_HEADER = 'X-Live-Secret';

    private const CONTROL_HEADER = 'X-Live-Control';

    private const CONTROL_MESSAGE = 'live-control:v1';

    private const SECRET_MIN_LENGTH = 32;

    private const TIMEOUT_SECONDS = 0.7;

    private const PREVIEW_MAX_BYTES = 2 * 1024 * 1024;

    private const LOOPBACK_HOSTS = ['127.0.0.1', '[::1]', 'localhost'];

    public function authorizeInternalRequest(Request $request): void
    {
        abort_unless($this->hasValidSecret($request), 403);

        $allowlist = $this->internalAllowlist();

        if ($allowlist !== []) {
            abort_unless(IpUtils::checkIp((string) $request->ip(), $allowlist), 403);
        }
    }

    public function hasValidSecret(Request $request): bool
    {
        $expected = $this->secret();
        $provided = trim((string) $request->header(self::SECRET_HEADER, ''));

        return $expected !== '' && $provided !== '' && hash_equals($expected, $provided);
    }

    /**
     * @return array{shown: string|null}|null
     */
    public function control(LiveSession $session): ?array
    {
        $request = $this->request();

        if ($request === null) {
            return null;
        }

        try {
            $response = $request->asJson()->acceptJson()->post('/control', [
                'session_id' => $session->id,
                'revision' => $session->revision,
                'desired' => $session->desired,
                'hidden' => $session->isHidden(),
            ]);
        } catch (Throwable) {
            return null;
        }

        if (! $response->ok() || $response->json('applied') !== true) {
            return null;
        }

        $shown = $response->json('shown');

        return ['shown' => in_array($shown, [LiveSession::SHOWN_GAME, LiveSession::SHOWN_CARD], true) ? $shown : null];
    }

    public function preview(): ?string
    {
        $request = $this->request();

        if ($request === null) {
            return null;
        }

        try {
            $response = $request->get('/preview.jpg');
        } catch (Throwable) {
            return null;
        }

        if (! $response->ok()) {
            return null;
        }

        $binary = $response->body();

        return str_starts_with($binary, "\xFF\xD8\xFF") && strlen($binary) <= self::PREVIEW_MAX_BYTES ? $binary : null;
    }

    private function request(): ?PendingRequest
    {
        $secret = $this->secret();
        $base = rtrim(trim((string) config('live.control_url', '')), '/');
        $host = strtolower((string) (parse_url($base, PHP_URL_HOST) ?: ''));

        if ($secret === '' || ! in_array($host, self::LOOPBACK_HOSTS, true)) {
            return null;
        }

        return Http::baseUrl($base)
            ->withHeaders([self::CONTROL_HEADER => hash_hmac('sha256', self::CONTROL_MESSAGE, $secret)])
            ->withoutRedirecting()
            ->connectTimeout(self::TIMEOUT_SECONDS)
            ->timeout(self::TIMEOUT_SECONDS);
    }

    public function hasUsableSecret(): bool
    {
        return $this->secret() !== '';
    }

    private function secret(): string
    {
        $secret = trim((string) config('live.secret', ''));

        return strlen($secret) >= self::SECRET_MIN_LENGTH ? $secret : '';
    }

    /**
     * @return list<string>
     */
    private function internalAllowlist(): array
    {
        $raw = config('live.internal_allowlist', '');
        $list = is_array($raw) ? $raw : preg_split('/[\s,]+/', (string) $raw, -1, PREG_SPLIT_NO_EMPTY);

        return array_values(array_filter(
            array_map(static fn ($ip): string => trim((string) $ip), $list ?: []),
            static fn (string $ip): bool => $ip !== '',
        ));
    }
}
