<?php

namespace App\Http\Requests\Games\Concerns;

trait ValidatesMediaIdentifiers
{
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
}
