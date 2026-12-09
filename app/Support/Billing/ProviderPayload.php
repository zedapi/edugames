<?php

namespace App\Support\Billing;

use Illuminate\Contracts\Database\Eloquent\CastsAttributes;
use Illuminate\Contracts\Encryption\DecryptException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;

/**
 * @implements CastsAttributes<array<string, mixed>|null, array<string, mixed>|null>
 */
class ProviderPayload implements CastsAttributes
{
    public const ENCRYPTED = 'encrypted';

    public function __construct(private readonly string $mode = 'plain') {}

    /**
     * A payload is readable whether it was written before or after the encrypted
     * release, so neither the deploy window nor a rollback can turn an audit row into
     * an exception on an operator surface.
     *
     * @return array<string, mixed>|null
     */
    public function get(Model $model, string $key, mixed $value, array $attributes): ?array
    {
        if ($value === null || $value === '') {
            return null;
        }

        $raw = (string) $value;

        try {
            $raw = Crypt::decryptString($raw);
        } catch (DecryptException) {
            //
        }

        $decoded = json_decode($raw, true);

        if (is_array($decoded)) {
            return $decoded;
        }

        Log::warning('billing.provider_payload.unreadable', [
            'model' => $model::class,
            'id' => $model->getKey(),
            'attribute' => $key,
        ]);

        return null;
    }

    /**
     * @return array<string, string|null>
     */
    public function set(Model $model, string $key, mixed $value, array $attributes): array
    {
        if ($value === null) {
            return [$key => null];
        }

        $encoded = (string) json_encode(
            $value,
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES,
        );

        return [$key => $this->mode === self::ENCRYPTED ? Crypt::encryptString($encoded) : $encoded];
    }
}
