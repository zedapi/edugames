<?php

namespace App\Services\Media;

use App\Models\MediaAsset;
use App\Models\User;
use App\Support\MediaAssetUrl;
use Closure;
use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

class CdnMediaClient
{
    private const ALLOWED_PRODUCTION_HOST = 'cdn.edugames.uz';

    private const BODY_SHA256 = 'UNSIGNED-PAYLOAD';

    // CDN contract: retry 503 (scanner/redis down) and network errors, never 4xx.
    private const SEND_ATTEMPTS = 2;

    private const RETRY_DELAY_MS = 300;

    /**
     * How much life a cached mint must still have left to be handed out. Caching one for
     * its full remaining life serves a nearly dead URL at the end of the window, and a
     * client that renews on "about to expire" then asks again, gets the same dying URL
     * back, and loops until the window rolls.
     */
    public const CACHE_MARGIN_SECONDS = 60;

    /** Maximum duration of the request retry ladder, or null when no timeout is set. */
    public static function requestTimeBudgetSeconds(): ?int
    {
        $timeout = (int) config('edugames.media.cdn.timeout', 60);
        if ($timeout <= 0) {
            return null;
        }

        $delayMs = self::RETRY_DELAY_MS * self::SEND_ATTEMPTS * (self::SEND_ATTEMPTS - 1) / 2;

        return self::SEND_ATTEMPTS * $timeout + (int) ceil($delayMs / 1000);
    }

    public function enabled(): bool
    {
        $enabled = (bool) config('edugames.media.cdn.enabled', false)
            && trim((string) config('edugames.media.cdn.hmac_secret')) !== ''
            && trim((string) config('edugames.media.cdn.internal_url')) !== '';

        if ($enabled) {
            $this->assertConfiguredHosts();
        }

        return $enabled;
    }

    public function uploadFile(UploadedFile $file, User $user, string $visibility = 'public'): array
    {
        $handle = fopen($file->getRealPath(), 'rb');

        if ($handle === false) {
            throw new RuntimeException('cdn_media_file_open_failed');
        }

        try {
            return $this->multipartUpload(
                $handle,
                $file->getClientOriginalName(),
                $file->getMimeType() ?: $file->getClientMimeType() ?: 'application/octet-stream',
                $user,
                $visibility,
            );
        } finally {
            fclose($handle);
        }
    }

    public function uploadContents(
        string $contents,
        string $originalName,
        ?string $mimeType,
        User $user,
        string $visibility = 'public',
    ): array {
        return $this->multipartUpload(
            $contents,
            $originalName,
            $mimeType ?: 'application/octet-stream',
            $user,
            $visibility,
        );
    }

    public function fetch(string $uuid, User $user): array
    {
        $path = $this->apiPath('/media/'.$uuid);

        $response = $this->send($user, 'GET', $path, ['media.download'],
            fn (PendingRequest $request): Response => $request->get($this->url($path)));
        $this->throwForCdnFailure($response);

        return $response->json('data') ?? [];
    }

    public function fetchAsset(MediaAsset $asset): array
    {
        $uuid = $this->cdnUuid($asset);

        if (! $uuid) {
            return [];
        }

        $user = new User;
        $user->forceFill(['id' => (int) $asset->user_id]);

        return $this->fetch($uuid, $user);
    }

    public function status(string $uuid, User $user): array
    {
        $path = $this->apiPath('/media/'.$uuid.'/status');

        $response = $this->send($user, 'GET', $path, ['media.download'],
            fn (PendingRequest $request): Response => $request->get($this->url($path)));
        $this->throwForCdnFailure($response);

        return $response->json('data') ?? [];
    }

    /**
     * `cacheSeconds` is what makes a mint reusable: the CDN snaps `exp` down to a boundary
     * computed from that number, so two mints inside one window return the identical URL.
     * Only then may the result be cached, and only for the URL's **own** remaining life —
     * never for `cacheSeconds`, because a mint taken mid-window expires before the window
     * does and a URL cached past its `exp` is a 403 in the reader's browser.
     *
     * Any future mint option that changes the URL must join the cache key with it.
     *
     * `scope: pages` narrows the credential to `/s/{uuid}/p/{n}.webp` and refuses the bare
     * document path; `document` is the default and reaches the page path as well, so it is
     * the wider of the two and never the one a reader receives.
     */
    public function signedUrl(
        MediaAsset $asset,
        User $user,
        int $expiresInSeconds = 300,
        ?int $cacheSeconds = null,
        ?string $scope = null,
    ): ?string {
        $uuid = $this->cdnUuid($asset);

        if (! $uuid) {
            return null;
        }

        if ($cacheSeconds === null) {
            return $this->mintSignedUrl($uuid, $user, $expiresInSeconds, null, $scope);
        }

        $key = 'cdn:signed-url:'.$uuid.':'.$cacheSeconds.':'.($scope ?? 'document');
        $cached = Cache::get($key);

        if (is_string($cached) && $cached !== '') {
            return $cached;
        }

        $url = $this->mintSignedUrl($uuid, $user, $expiresInSeconds, $cacheSeconds, $scope);
        $ttl = $url === null ? 0 : self::remainingLife($url) - self::CACHE_MARGIN_SECONDS;

        if ($url !== null && $ttl > 0) {
            Cache::put($key, $url, $ttl);
        }

        return $url;
    }

    private function mintSignedUrl(
        string $uuid,
        User $user,
        int $expiresInSeconds,
        ?int $cacheSeconds,
        ?string $scope = null,
    ): ?string {
        $path = $this->apiPath('/media/'.$uuid.'/signed-url');
        $payload = ['expires_in_seconds' => $expiresInSeconds];

        if ($cacheSeconds !== null) {
            $payload['cache_seconds'] = $cacheSeconds;
        }

        if ($scope !== null) {
            $payload['scope'] = $scope;
        }

        $response = $this->send($user, 'POST', $path, ['media.download'],
            fn (PendingRequest $request): Response => $request->post($this->url($path), $payload));
        $this->throwForCdnFailure($response);
        $data = $response->json('data') ?? [];

        return MediaAssetUrl::sanitizeCdnUrl($data['url'] ?? null);
    }

    /**
     * A URL whose `exp` cannot be read is never cached: an unreadable expiry is not a long
     * one.
     */
    private static function remainingLife(string $url): int
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);
        $exp = (int) ($query['exp'] ?? 0);

        return $exp > 0 ? max(0, $exp - time()) : 0;
    }

    public function delete(MediaAsset $asset): void
    {
        $uuid = $this->cdnUuid($asset);

        if (! $uuid) {
            return;
        }

        $this->deleteByUuid($uuid, (int) $asset->user_id);
    }

    public function deleteByUuid(string $uuid, int $userId): void
    {
        $user = new User;
        $user->forceFill(['id' => $userId]);

        $path = $this->apiPath('/media/'.$uuid);
        $response = $this->send($user, 'DELETE', $path, ['media.delete', 'media.admin'],
            fn (PendingRequest $request): Response => $request->delete($this->url($path)));

        if ($response->status() !== 404) {
            $this->throwForCdnFailure($response);
        }
    }

    /**
     * @return array{status: int, media: array<string, mixed>, edge_purge: string}
     */
    public function block(MediaAsset $asset): array
    {
        return $this->moderate($asset, 'block');
    }

    /**
     * @return array{status: int, media: array<string, mixed>, edge_purge: string}
     */
    public function unblock(MediaAsset $asset): array
    {
        return $this->moderate($asset, 'unblock');
    }

    /**
     * 422 is an answer (the file was never servable), not an outage, so it must not go
     * through the failure path that treats every non-2xx as a transport error. The
     * service spends that one status on both meanings under a single `validation_failed`
     * body, and `/unblock` never answers it at all, so only a `/block` whose object reads
     * back as unservable may be reported as a finished takedown.
     *
     * @return array{status: int, media: array<string, mixed>, edge_purge: string}
     */
    private function moderate(MediaAsset $asset, string $action): array
    {
        $uuid = $this->cdnUuid($asset);

        if (! $uuid) {
            return ['status' => 422, 'media' => [], 'edge_purge' => ''];
        }

        $user = new User;
        $user->forceFill(['id' => (int) $asset->user_id]);

        $path = $this->apiPath('/media/'.$uuid.'/'.$action);
        // A bodyless `post()` sends `[]` under `application/json`, a JSON *array*. The block
        // endpoint reads an object (`BlockRequest`, whose `reason` defaults to empty), so the
        // array failed body validation with 422 before the asset was ever examined — and this
        // client reads 422 as "nothing was being served", which reported every takedown as
        // complete while the bytes stayed served. The object is what the contract takes.
        $response = $this->send($user, 'POST', $path, ['media.admin'],
            fn (PendingRequest $request): Response => $request->post($this->url($path), ['reason' => '']));

        $data = $response->json('data');
        $media = is_array($data) ? $data : [];

        if ($response->status() === 422 && $action === 'block' && $this->servesNothing($asset)) {
            return [
                'status' => 422,
                'media' => $media,
                'edge_purge' => (string) ($media['edge_purge'] ?? ''),
            ];
        }

        $this->throwForCdnFailure($response);

        return [
            'status' => $response->status(),
            'media' => $media,
            'edge_purge' => (string) ($media['edge_purge'] ?? ''),
        ];
    }

    /**
     * The object itself, not the refusal, says whether anything was being served. An
     * unreadable object counts as serving: an operator told to look again costs less
     * than bytes reported as blocked while they are still reachable.
     */
    private function servesNothing(MediaAsset $asset): bool
    {
        try {
            $media = $this->fetchAsset($asset);
        } catch (RuntimeException) {
            return false;
        }

        if ($media === []) {
            return false;
        }

        return ($media['status'] ?? '') !== 'ready' || ($media['unavailable_reason'] ?? null) !== null;
    }

    public function cdnUuid(MediaAsset $asset): ?string
    {
        $uuid = data_get($asset->metadata, 'cdn.uuid');

        return is_string($uuid) && Str::isUuid($uuid) ? $uuid : null;
    }

    private function multipartUpload(
        mixed $contents,
        string $originalName,
        string $mimeType,
        User $user,
        string $visibility,
    ): array {
        $path = $this->apiPath('/media/upload');
        $filename = $this->uploadFilename($originalName, $mimeType);

        $response = $this->send($user, 'POST', $path, ['media.upload', 'media.download'],
            function (PendingRequest $request) use ($contents, $filename, $mimeType, $visibility, $path): Response {
                if (is_resource($contents)) {
                    rewind($contents);
                }

                return $request->asMultipart()
                    ->attach('file', $contents, $filename, [
                        'Content-Type' => $mimeType,
                    ])
                    ->post($this->url($path), [
                        'visibility' => $visibility === 'public' ? 'public' : 'private',
                    ]);
            });

        $this->throwForCdnFailure($response);

        $data = $response->json('data') ?? [];

        if (! is_string($data['uuid'] ?? null)) {
            throw new RuntimeException('cdn_media_invalid_response');
        }

        return $data;
    }

    private function throwForCdnFailure(Response $response): void
    {
        if ($response->failed()) {
            throw CdnMediaException::http($response->status());
        }
    }

    /**
     * Each attempt rebuilds the request so retries carry a fresh nonce and
     * timestamp — reusing either is rejected by the CDN's replay protection.
     *
     * @param  array<int, string>  $permissions
     * @param  Closure(PendingRequest): Response  $dispatch
     */
    private function send(User $user, string $method, string $path, array $permissions, Closure $dispatch): Response
    {
        $budget = app(CdnTimeBudget::class);

        for ($attempt = 1; ; $attempt++) {
            if ($budget->spent()) {
                throw CdnMediaException::transport();
            }

            try {
                $response = $dispatch($this->request($user, $method, $path, $permissions));

                if ($response->status() !== 503 || $attempt >= self::SEND_ATTEMPTS) {
                    return $response;
                }
            } catch (ConnectionException) {
                if ($attempt >= self::SEND_ATTEMPTS) {
                    throw CdnMediaException::transport();
                }
            }

            $budget->pause(self::RETRY_DELAY_MS * $attempt);
        }
    }

    private function request(User $user, string $method, string $path, array $permissions): PendingRequest
    {
        $request = Http::acceptJson()
            ->connectTimeout((int) config('edugames.media.cdn.connect_timeout', 10))
            ->timeout(app(CdnTimeBudget::class)->timeout((int) config('edugames.media.cdn.timeout', 60)));

        $caBundle = trim((string) config('edugames.media.cdn.ca_bundle'));
        if ($caBundle !== '') {
            $request = $request->withOptions(['verify' => $caBundle]);
        }

        return $request->withHeaders($this->headers($user, $method, $path, $permissions));
    }

    private function headers(User $user, string $method, string $path, array $permissions): array
    {
        $timestamp = (string) time();
        $nonce = (string) Str::uuid();
        $userId = (string) $user->getKey();
        $permissionsHeader = implode(',', array_values(array_unique($permissions)));

        return [
            'X-Edugames-Timestamp' => $timestamp,
            'X-Edugames-Nonce' => $nonce,
            'X-Edugames-User-Id' => $userId,
            'X-Edugames-Roles' => '',
            'X-Edugames-Permissions' => $permissionsHeader,
            'X-Edugames-Body-SHA256' => self::BODY_SHA256,
            'X-Edugames-Signature' => $this->signatureFor($method, $path, $timestamp, $nonce, $userId, $permissionsHeader),
        ];
    }

    /**
     * base64url(HMAC-SHA256) over the 7-line canonical string from the CDN
     * contract. Covered by the documented test vector in CdnMediaClientTest.
     */
    public function signatureFor(
        string $method,
        string $path,
        string $timestamp,
        string $nonce,
        string $userId,
        string $permissions,
        ?string $bodySha256 = null,
    ): string {
        $canonical = implode("\n", [
            strtoupper($method),
            $path,
            $timestamp,
            $nonce,
            strtolower($bodySha256 ?? self::BODY_SHA256),
            $userId,
            $permissions,
        ]);

        $secret = (string) config('edugames.media.cdn.hmac_secret');
        $digest = hash_hmac('sha256', $canonical, $secret, binary: true);

        return rtrim(strtr(base64_encode($digest), '+/', '-_'), '=');
    }

    private function apiPath(string $path): string
    {
        return rtrim((string) config('edugames.media.cdn.api_prefix', '/api/v1'), '/')
            .'/'.ltrim($path, '/');
    }

    private function url(string $path): string
    {
        $this->assertConfiguredHosts();

        return rtrim((string) config('edugames.media.cdn.internal_url'), '/').$path;
    }

    private function assertConfiguredHosts(): void
    {
        if (! app()->isProduction()) {
            return;
        }

        $this->assertAllowedCdnHost((string) config('edugames.media.cdn.base_url'));
        $this->assertAllowedCdnHost((string) config('edugames.media.cdn.internal_url'));
    }

    private function assertAllowedCdnHost(string $url): void
    {
        $host = strtolower((string) parse_url($url, PHP_URL_HOST));

        if ($host !== self::ALLOWED_PRODUCTION_HOST) {
            throw new RuntimeException('CDN media host must be cdn.edugames.uz.');
        }
    }

    private function safeOriginalName(string $originalName): string
    {
        $name = trim(str_replace(["\0", '/', '\\'], '', $originalName));

        return Str::limit($name !== '' ? $name : 'upload', 180, '');
    }

    private function uploadFilename(string $originalName, string $mimeType): string
    {
        $safeName = $this->safeOriginalName($originalName);
        $originalExtension = $this->safeExtension((string) pathinfo($safeName, PATHINFO_EXTENSION));
        $extension = $this->extensionForMime($mimeType, $originalExtension) ?? $originalExtension;

        if ($extension === '') {
            $extension = 'bin';
        }

        $baseName = Str::slug((string) pathinfo($safeName, PATHINFO_FILENAME));
        if ($baseName === '') {
            $baseName = 'upload';
        }

        return Str::limit($baseName, 120, '').'.'.$extension;
    }

    private function extensionForMime(string $mimeType, string $originalExtension): ?string
    {
        $mimeType = strtolower(trim(Str::before($mimeType, ';')));

        return match ($mimeType) {
            'image/jpeg', 'image/jpg' => 'jpg',
            'image/png' => 'png',
            'image/gif' => 'gif',
            'image/webp' => 'webp',
            'image/avif', 'image/avif-sequence' => 'avif',
            'application/pdf' => 'pdf',
            'video/mp4' => 'mp4',
            'video/quicktime' => 'mov',
            'video/webm' => 'webm',
            'video/x-matroska' => 'mkv',
            'audio/mpeg', 'audio/mp3' => 'mp3',
            'audio/wav', 'audio/x-wav' => 'wav',
            'audio/mp4', 'audio/x-m4a' => 'm4a',
            'audio/ogg', 'application/ogg' => 'ogg',
            'application/msword' => 'doc',
            'application/vnd.ms-excel' => 'xls',
            'application/vnd.ms-powerpoint' => 'ppt',
            'application/vnd.openxmlformats-officedocument.wordprocessingml.document' => 'docx',
            'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet' => 'xlsx',
            'application/vnd.openxmlformats-officedocument.presentationml.presentation' => 'pptx',
            'application/zip', 'application/x-zip', 'application/x-zip-compressed' => $this->zipLikeExtension($originalExtension),
            default => null,
        };
    }

    private function zipLikeExtension(string $originalExtension): string
    {
        return in_array($originalExtension, ['docx', 'xlsx', 'pptx', 'zip'], true)
            ? $originalExtension
            : 'zip';
    }

    private function safeExtension(string $extension): string
    {
        return strtolower(preg_replace('/[^a-z0-9]/i', '', $extension) ?? '');
    }
}
