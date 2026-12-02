<?php

namespace App\Support;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;

class MediaIdentifier
{
    /**
     * Clients identify a media asset by its uuid. A builder draft saved before the
     * uuid switch (14-day retention) may still carry the legacy integer key, so it
     * is accepted as a deprecated fallback and may be dropped once that window has
     * elapsed post-deploy.
     *
     * @param  array<string, mixed>  $data
     */
    public static function fromInput(array $data, string $uuidKey, string $legacyKey): int|string|null
    {
        $uuidValue = $data[$uuidKey] ?? '';
        $uuid = is_scalar($uuidValue) ? trim((string) $uuidValue) : '';

        if ($uuid !== '' && Str::isUuid($uuid)) {
            return $uuid;
        }

        $legacyId = isset($data[$legacyKey]) && is_numeric($data[$legacyKey]) ? (int) $data[$legacyKey] : 0;

        return $legacyId > 0 ? $legacyId : null;
    }

    public static function normalize(mixed $value): int|string|null
    {
        if (is_string($value) && Str::isUuid(trim($value))) {
            return trim($value);
        }

        $id = is_numeric($value) ? (int) $value : 0;

        return $id > 0 ? $id : null;
    }

    /**
     * Constrains an already owner-scoped query to the given identifier.
     *
     * @template TModel of \Illuminate\Database\Eloquent\Model
     *
     * @param  Builder<TModel>  $query
     * @return Builder<TModel>
     */
    public static function scope(Builder $query, int|string $identifier): Builder
    {
        if (is_string($identifier)) {
            return $query->where('uuid', $identifier);
        }

        return $query->whereKey($identifier);
    }
}
