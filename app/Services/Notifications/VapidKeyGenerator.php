<?php

namespace App\Services\Notifications;

use Illuminate\Support\Arr;
use Jose\Component\Core\Util\Base64UrlSafe;
use Minishlink\WebPush\VAPID;
use RuntimeException;
use Throwable;

class VapidKeyGenerator
{
    public function __construct(
        private readonly P256KeyMaterialGenerator $generator,
    ) {}

    /**
     * @return array{publicKey: string, privateKey: string}
     */
    public function generate(): array
    {
        try {
            $keys = VAPID::createVapidKeys();

            if ($this->valid($keys)) {
                return $keys;
            }
        } catch (Throwable $exception) {
            report($exception);
        }

        return $this->generateWithNode();
    }

    /**
     * @return array{publicKey: string, privateKey: string}
     */
    private function generateWithNode(): array
    {
        $decoded = $this->generator->generateJwk();
        $publicKeyBytes = "\x04"
            .Base64UrlSafe::decodeNoPadding((string) Arr::get($decoded, 'x', ''))
            .Base64UrlSafe::decodeNoPadding((string) Arr::get($decoded, 'y', ''));
        $privateKeyBytes = Base64UrlSafe::decodeNoPadding((string) Arr::get($decoded, 'd', ''));
        $keys = [
            'publicKey' => Base64UrlSafe::encodeUnpadded($publicKeyBytes),
            'privateKey' => Base64UrlSafe::encodeUnpadded($privateKeyBytes),
        ];

        if (! $this->valid($keys)) {
            throw new RuntimeException('Unable to generate VAPID keys with Node fallback.');
        }

        return $keys;
    }

    /**
     * @param  array{publicKey?: string, privateKey?: string}  $keys
     */
    private function valid(array $keys): bool
    {
        return trim((string) ($keys['publicKey'] ?? '')) !== ''
            && trim((string) ($keys['privateKey'] ?? '')) !== '';
    }
}
