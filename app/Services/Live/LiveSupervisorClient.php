<?php

namespace App\Services\Live;

use App\Models\LiveSession;
use Illuminate\Http\Client\Response;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Http;
use SensitiveParameter;
use Symfony\Component\HttpFoundation\IpUtils;
use Throwable;

class LiveSupervisorClient
{
    public const SECRET_HEADER = 'X-Live-Secret';

    private const VERSION = 2;

    private const TIMEOUT_SECONDS = 0.7;

    private const STATE_TIMEOUT_SECONDS = 1.5;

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
     * @return array{shown: string|null, sound: mixed}|null
     */
    public function control(LiveSession $session): ?array
    {
        $reply = $this->call('POST', '/control', self::TIMEOUT_SECONDS, ['session' => $session->order()]);

        if ($reply === null || ! $reply->ok() || $reply->json('applied') !== true || $reply->json('revision') !== $session->revision) {
            return null;
        }

        $shown = $reply->json('shown');

        return ['shown' => in_array($shown, LiveSession::SHOWN, true) ? $shown : null, 'sound' => $reply->json('sound')];
    }

    public function preview(): ?string
    {
        $reply = $this->call('GET', '/preview.jpg', self::TIMEOUT_SECONDS);

        if ($reply === null || ! $reply->ok()) {
            return null;
        }

        $binary = $reply->body();

        return str_starts_with($binary, "\xFF\xD8\xFF") && strlen($binary) <= self::PREVIEW_MAX_BYTES ? $binary : null;
    }

    public function roomRefusal(): ?string
    {
        $reply = $this->call('GET', '/state', self::STATE_TIMEOUT_SECONDS);

        return match (true) {
            $reply === null || ! $reply->ok() => $this->isOldService() ? 'service_old' : 'service_unreachable',
            $reply->json('version') !== self::VERSION => 'service_old',
            $reply->json('sound') !== true => 'sound_missing',
            $reply->json('game') !== true => 'game_unreachable',
            default => null,
        };
    }

    public function showRefusal(string $locale): ?string
    {
        $reply = $this->call('GET', '/state', self::STATE_TIMEOUT_SECONDS);

        return match (true) {
            $reply === null || ! $reply->ok() => $this->isOldService() ? 'service_old' : 'service_unreachable',
            $reply->json('version') !== self::VERSION, ! in_array($locale, (array) $reply->json('show'), true) => 'service_old',
            default => null,
        };
    }

    public function soundRefusal(): ?string
    {
        $reply = $this->call('GET', '/state', self::STATE_TIMEOUT_SECONDS);

        return match (true) {
            $reply === null || ! $reply->ok() => 'sound_silent',
            $reply->json('sound_switches') !== true => 'sound_old',
            default => null,
        };
    }

    private function isOldService(): bool
    {
        $base = $this->base();

        if ($base === null) {
            return false;
        }

        try {
            $reply = Http::withoutRedirecting()->withOptions(['proxy' => ''])->connectTimeout(self::TIMEOUT_SECONDS)->timeout(self::TIMEOUT_SECONDS)->get($base.'/healthz');
        } catch (Throwable) {
            return false;
        }

        return $reply->ok() && $reply->json('version') !== self::VERSION;
    }

    /**
     * @param  array<string, mixed>|null  $payload
     */
    private function call(string $method, string $path, float $seconds, #[SensitiveParameter] ?array $payload = null): ?Response
    {
        $base = $this->base();
        $call = $base === null ? null : LiveSignedCall::make(LiveSignedCall::CONTROL_LABEL, $method, $path, $payload);

        if ($call === null) {
            return null;
        }

        try {
            return $call->accept($call->send(Http::createPendingRequest(), $base, $seconds));
        } catch (Throwable) {
            return null;
        }
    }

    private function base(): ?string
    {
        $base = rtrim(trim((string) config('live.control_url', '')), '/');

        return in_array(strtolower((string) (parse_url($base, PHP_URL_HOST) ?: '')), self::LOOPBACK_HOSTS, true) ? $base : null;
    }

    public function hasUsableSecret(): bool
    {
        return $this->secret() !== '';
    }

    private function secret(): string
    {
        return LiveSignedCall::secret();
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
