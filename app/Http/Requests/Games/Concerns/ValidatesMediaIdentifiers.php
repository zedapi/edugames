<?php

namespace App\Http\Requests\Games\Concerns;

use App\Models\MediaAsset;
use Illuminate\Support\Str;

trait ValidatesMediaIdentifiers
{
    private const STORED_MEDIA = [
        'existing_cover_media',
        'existing_media',
        'left_existing_media',
        'right_existing_media',
        'existing_background',
    ];

    /**
     * Clients send the asset uuid. The legacy integer key stays accepted as a
     * deprecated draft-compat fallback: builder drafts are retained 14 days and a
     * stale JS bundle may still post it. Removable once that window has elapsed
     * post-deploy.
     *
     * @return array<string, array<int, string>>
     */
    private function mediaIdentifierRules(string $uuidKey, string $legacyKey): array
    {
        return [
            $uuidKey => ['nullable', 'string', 'uuid', 'exists:media_assets,uuid'],
            $legacyKey => ['nullable', 'integer', 'exists:media_assets,id'],
        ];
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function coverMediaRules(): array
    {
        return [
            ...$this->mediaIdentifierRules('cover_media_uuid', 'cover_media_id'),
            ...$this->mediaIdentifierRules('existing_cover_media_uuid', 'existing_cover_media_id'),
        ];
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function questionMediaRules(string $prefix = ''): array
    {
        return [
            ...$this->mediaIdentifierRules($prefix.'temp_image_uuid', $prefix.'temp_image_id'),
            ...$this->mediaIdentifierRules($prefix.'existing_media_uuid', $prefix.'existing_media_id'),
        ];
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function matchPairSideMediaRules(string $prefix, string $side): array
    {
        return [
            ...$this->mediaIdentifierRules($prefix.$side.'_temp_image_uuid', $prefix.$side.'_temp_image_id'),
            ...$this->mediaIdentifierRules($prefix.$side.'_existing_media_uuid', $prefix.$side.'_existing_media_id'),
        ];
    }

    /**
     * @return array<string, array<int, string>>
     */
    private function groupBackgroundMediaRules(string $prefix): array
    {
        return [
            ...$this->mediaIdentifierRules($prefix.'temp_background_uuid', $prefix.'temp_background_id'),
            ...$this->mediaIdentifierRules($prefix.'existing_background_uuid', $prefix.'existing_background_id'),
        ];
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function mediaUuidInput(array $data, string $uuidKey): mixed
    {
        $value = $data[$uuidKey] ?? null;

        if (! is_scalar($value)) {
            return $value;
        }

        $uuid = trim((string) $value);

        return $uuid !== '' ? $uuid : null;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function hasMediaIdentifier(array $data, string $uuidKey, string $legacyKey): bool
    {
        foreach ([$uuidKey, $legacyKey] as $key) {
            $value = $data[$key] ?? '';

            if (is_scalar($value) && trim((string) $value) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * @param  iterable<int, array<array-key, mixed>>  $lists  rows keyed by the most rows the rules allow
     * @return array<int|string, true>
     */
    private function purgedMedia(iterable $lists): array
    {
        $purged = [];

        foreach ($lists as $maxRows => $rows) {
            if (count($rows) > $maxRows) {
                return [];
            }

            foreach ($rows as $row) {
                foreach (is_array($row) ? $this->storedMedia($row) : [] as $identifier) {
                    $purged[$identifier] = true;
                }
            }
        }

        foreach (array_chunk(array_keys($purged), 500) as $chunk) {
            MediaAsset::withTrashed()
                ->whereIn('uuid', array_filter($chunk, is_string(...)))
                ->orWhereIn('id', array_filter($chunk, is_int(...)))
                ->get(['id', 'uuid'])
                ->each(function (MediaAsset $asset) use (&$purged): void {
                    unset($purged[(int) $asset->getKey()], $purged[Str::lower((string) $asset->uuid)]);
                });
        }

        return $purged;
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @param  array<int|string, true>  $purged
     * @return array<array-key, mixed>
     */
    private function withoutPurgedMedia(array $row, array $purged): array
    {
        foreach ($this->storedMedia($row) as $field => $identifier) {
            if (isset($purged[$identifier])) {
                $row[$field] = null;
            }
        }

        return $row;
    }

    /**
     * @param  array<array-key, mixed>  $row
     * @return array<string, int|string>
     */
    private function storedMedia(array $row): array
    {
        $stored = [];

        foreach (self::STORED_MEDIA as $name) {
            $uuid = $row[$name.'_uuid'] ?? null;
            $legacyId = $row[$name.'_id'] ?? null;

            if (is_string($uuid) && Str::isUuid(trim($uuid))) {
                $stored[$name.'_uuid'] = Str::lower(trim($uuid));
            }

            if (is_numeric($legacyId) && (int) $legacyId > 0) {
                $stored[$name.'_id'] = (int) $legacyId;
            }
        }

        return $stored;
    }
}
