<?php

namespace App\Services\Notifications;

use Illuminate\Support\Arr;
use RuntimeException;
use Symfony\Component\Process\Process;

class P256KeyMaterialGenerator
{
    /**
     * @return array{kty: string, crv: string, x: string, y: string, d: string}
     */
    public function generateJwk(): array
    {
        $script = <<<'NODE'
const { generateKeyPairSync } = require('crypto');

const { publicKey, privateKey } = generateKeyPairSync('ec', {
  namedCurve: 'prime256v1',
  publicKeyEncoding: { format: 'jwk' },
  privateKeyEncoding: { format: 'jwk' },
});

process.stdout.write(JSON.stringify({
  kty: 'EC',
  crv: 'P-256',
  x: publicKey.x,
  y: publicKey.y,
  d: privateKey.d,
}));
NODE;

        $process = new Process(['node', '-e', $script], base_path());
        $process->setTimeout(15);
        $process->mustRun();

        /** @var array{kty?: mixed, crv?: mixed, x?: mixed, y?: mixed, d?: mixed} $decoded */
        $decoded = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        $jwk = [
            'kty' => (string) Arr::get($decoded, 'kty', ''),
            'crv' => (string) Arr::get($decoded, 'crv', ''),
            'x' => (string) Arr::get($decoded, 'x', ''),
            'y' => (string) Arr::get($decoded, 'y', ''),
            'd' => (string) Arr::get($decoded, 'd', ''),
        ];

        if (! $this->valid($jwk)) {
            throw new RuntimeException('Unable to generate P-256 key material with Node fallback.');
        }

        return $jwk;
    }

    /**
     * @param  array{kty?: string, crv?: string, x?: string, y?: string, d?: string}  $jwk
     */
    private function valid(array $jwk): bool
    {
        return ($jwk['kty'] ?? '') === 'EC'
            && ($jwk['crv'] ?? '') === 'P-256'
            && trim((string) ($jwk['x'] ?? '')) !== ''
            && trim((string) ($jwk['y'] ?? '')) !== ''
            && trim((string) ($jwk['d'] ?? '')) !== '';
    }
}
