<?php

namespace App\Http\Controllers;

use App\Models\MediaAsset;
use App\Services\Media\CdnMediaClient;
use App\Support\CdnAssetMetadata;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;

/**
 * Terminal state changes pushed by the CDN, replacing the upload poll.
 *
 * Only two events exist. `media.quarantined` is never sent: an infected file arrives as
 * `media.failed` with `scan_status: quarantined`, so a handler that switches on the event
 * name alone would sit silent on exactly the case that matters.
 */
class CdnMediaWebhookController extends Controller
{
    private const REQUIRED_PERMISSION = 'media.webhook';

    private const MAX_SKEW_SECONDS = 300;

    /**
     * Long enough to cover the CDN's own retry ladder (5/20/60/180 s), so a redelivery of
     * an event already applied is answered rather than applied twice.
     */
    private const NONCE_TTL_SECONDS = 900;

    public function __construct(
        private readonly CdnMediaClient $cdn,
    ) {}

    public function __invoke(Request $request): JsonResponse
    {
        if (! $this->cdn->enabled()) {
            return response()->json(['detail' => 'disabled'], 404);
        }

        $timestamp = (string) $request->header('X-Edugames-Timestamp', '');
        $nonce = (string) $request->header('X-Edugames-Nonce', '');
        $userId = (string) $request->header('X-Edugames-User-Id', '');
        $permissions = (string) $request->header('X-Edugames-Permissions', '');
        $bodyDigest = strtolower(trim((string) $request->header('X-Edugames-Body-SHA256', '')));
        $signature = (string) $request->header('X-Edugames-Signature', '');
        $body = $request->getContent();

        if ($timestamp === '' || $nonce === '' || $userId === '' || $signature === '') {
            return $this->refuse('missing_headers');
        }

        if (abs(time() - (int) $timestamp) > self::MAX_SKEW_SECONDS) {
            return $this->refuse('request_expired');
        }

        // The digest is inside the signature, so a mismatch here is a tampered body rather
        // than a mistake: verify it before spending an HMAC on the wrong bytes.
        if ($bodyDigest === '' || ! hash_equals(hash('sha256', $body), $bodyDigest)) {
            return $this->refuse('body_digest_mismatch');
        }

        $expected = $this->cdn->signatureFor(
            'POST',
            $request->getPathInfo(),
            $timestamp,
            $nonce,
            $userId,
            $permissions,
            $bodyDigest,
        );

        if (! hash_equals($expected, $signature)) {
            return $this->refuse('invalid_signature');
        }

        if (! in_array(self::REQUIRED_PERMISSION, array_map('trim', explode(',', $permissions)), true)) {
            return $this->refuse('insufficient_permissions');
        }

        // Delivery is at-least-once. A replayed nonce is answered `2xx` and not applied
        // again: refusing it would make the CDN retry a message we already handled.
        if (! Cache::add('cdn:webhook:nonce:'.hash('sha256', $nonce), true, self::NONCE_TTL_SECONDS)) {
            return response()->json(['status' => 'duplicate']);
        }

        $payload = json_decode($body, true);
        $data = is_array($payload) ? (array) ($payload['data'] ?? []) : [];
        $uuid = (string) ($data['uuid'] ?? '');

        if ($uuid === '') {
            return $this->refuse('missing_uuid', 422);
        }

        $asset = MediaAsset::query()
            ->where('metadata->cdn->uuid', $uuid)
            ->first();

        if (! $asset instanceof MediaAsset) {
            // Acknowledged, not applied: an asset this application never stored is the
            // CDN's to forget, and refusing would earn four more deliveries of it.
            return response()->json(['status' => 'unknown_asset']);
        }

        $metadata = (array) ($asset->metadata ?? []);
        $existing = (array) ($metadata['cdn'] ?? []);
        $metadata['cdn'] = array_merge($existing, CdnAssetMetadata::project($data, $existing));

        $asset->forceFill(['metadata' => $metadata])->save();

        Log::info('cdn.media.webhook.applied', [
            'media_asset_id' => (int) $asset->getKey(),
            'event' => (string) ($payload['event'] ?? ''),
            'status' => (string) ($data['status'] ?? ''),
            'scan_status' => (string) ($data['scan_status'] ?? ''),
        ]);

        return response()->json(['status' => 'applied']);
    }

    private function refuse(string $reason, int $status = 401): JsonResponse
    {
        Log::warning('cdn.media.webhook.refused', ['reason' => $reason]);

        return response()->json(['detail' => $reason], $status);
    }
}
