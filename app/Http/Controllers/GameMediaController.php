<?php

namespace App\Http\Controllers;

use App\Models\ContentItem;
use App\Models\ContentSet;
use App\Models\MediaAsset;
use App\Services\Games\GameContentService;
use App\Services\Media\CdnMediaException;
use App\Services\Media\CdnMediaRefused;
use App\Support\MediaAssetUrl;
use App\Support\MediaIdentifier;
use App\Support\QueryParam;
use App\Support\UploadPolicy;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use RuntimeException;
use Symfony\Component\HttpFoundation\StreamedResponse;

class GameMediaController extends Controller
{
    public function __construct(
        private readonly GameContentService $games,
    ) {}

    public function uploadQuestionImage(Request $request, string $locale): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && ! $user->isBanned(), 403);

        $validated = $this->validateImageUploadPayload(
            $request,
            (int) config('games.questions.image_max_kb', UploadPolicy::DEFAULT_IMAGE_MAX_KB),
            (array) config('games.questions.image_mimetypes', []),
            (int) config('games.questions.image_max_width', 4096),
            (int) config('games.questions.image_max_height', 4096),
            $this->replaceMediaRules(),
        );

        if ($validated instanceof JsonResponse) {
            return $validated;
        }

        try {
            $asset = $this->games->uploadTemporaryQuestionImage(
                $user,
                $validated['image'],
                $this->replaceMediaIdentifier($validated),
            );
        } catch (CdnMediaRefused $e) {
            return $this->refusedUploadResponse($e);
        } catch (RuntimeException $e) {
            return $this->cdnUploadFailureResponse($e);
        }

        return $this->uploadedImageResponse($asset, $this->questionPreviewUrl($asset, $locale));
    }

    public function uploadCoverImage(Request $request, string $locale): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && ! $user->isBanned(), 403);

        $validated = $this->validateImageUploadPayload(
            $request,
            (int) config('games.cover.max_kb', UploadPolicy::DEFAULT_IMAGE_MAX_KB),
            (array) config('games.cover.mimetypes', []),
            (int) config('games.cover.max_width', 4096),
            (int) config('games.cover.max_height', 4096),
            $this->replaceMediaRules(),
        );

        if ($validated instanceof JsonResponse) {
            return $validated;
        }

        try {
            $asset = $this->games->uploadTemporaryCoverImage(
                $user,
                $validated['image'],
                $this->replaceMediaIdentifier($validated),
            );
        } catch (CdnMediaRefused $e) {
            return $this->refusedUploadResponse($e);
        } catch (RuntimeException $e) {
            return $this->cdnUploadFailureResponse($e);
        }

        return $this->uploadedImageResponse($asset, MediaAssetUrl::isCdnBacked($asset)
            ? (MediaAssetUrl::cdnPreviewUrl($asset) ?? '')
            : route('games.cover-temp-image', ['locale' => $locale, 'mediaAsset' => $asset->uuid], false));
    }

    /**
     * The state of a temporary image the uploader owns. A state that is already terminal or
     * already servable is answered from the stored projection; only a pending one is read from
     * the CDN, because no webhook is delivered today, so such a row changes only when something
     * asks.
     */
    public function temporaryImageState(Request $request, string $locale, string $mediaAsset): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && ! $user->isBanned(), 403);

        $asset = MediaAsset::query()
            ->where('uuid', $mediaAsset)
            ->where('user_id', $user->getKey())
            ->whereIn('kind', [
                GameContentService::TEMP_QUESTION_IMAGE_KIND,
                GameContentService::TEMP_COVER_IMAGE_KIND,
            ])
            ->first();

        abort_unless($asset instanceof MediaAsset, 404);

        $cdn = (array) data_get($asset->metadata, 'cdn');

        // The stored state is read first: a state that is already terminal, or already servable,
        // cannot change by asking again, so only a pending one spends a CDN call, and parallel
        // polls of one asset share it
        if (MediaAssetUrl::cdnTerminalUnusable($cdn) === null && ! MediaAssetUrl::cdnAssetIsServable($asset)) {
            $cacheKey = 'games:media-state:'.$asset->uuid;
            $cached = Cache::get($cacheKey);

            if ($cached instanceof MediaAsset) {
                $asset = $cached;
            } else {
                // Parallel polls of one asset take turns rather than each spending a CDN call,
                // as the self-healing image route already does.
                $lock = Cache::lock($cacheKey.':lock', self::stateLockSeconds());

                try {
                    $asset = $lock->block(3, function () use ($cacheKey, $asset): MediaAsset {
                        $fresh = Cache::get($cacheKey);

                        if ($fresh instanceof MediaAsset) {
                            return $fresh;
                        }

                        $fresh = $this->games->refreshCdnState($asset);
                        Cache::put($cacheKey, $fresh, now()->addSeconds(5));

                        return $fresh;
                    });
                } catch (LockTimeoutException) {
                    // Another request is already asking; this one answers from what is stored.
                }
            }

            $cdn = (array) data_get($asset->metadata, 'cdn');
        }

        $reason = MediaAssetUrl::cdnTerminalUnusable($cdn);

        if ($reason !== null) {
            // One terminal state whatever the CDN refused for, so the client only needs to stop
            // waiting. The category travels only in the sentence the uploader reads, which names
            // the check that refused the file but never a moderation verdict (O-265 OD-6).
            $reference = substr((string) ($cdn['uuid'] ?? ''), 0, 8) ?: null;

            return response()->json([
                'data' => [
                    'media_uuid' => (string) $asset->uuid,
                    'state' => 'refused',
                    'reference' => $reference,
                    'message' => $this->refusalMessage($reason, $reference),
                ],
            ]);
        }

        // A CDN-backed asset answers only with its own preview: the origin route would hand the
        // client a URL that 404s while the CDN is still working
        $previewUrl = MediaAssetUrl::isCdnBacked($asset)
            ? (MediaAssetUrl::cdnPreviewUrl($asset) ?? '')
            : ($asset->kind === GameContentService::TEMP_COVER_IMAGE_KIND
                ? route('games.cover-temp-image', ['locale' => $locale, 'mediaAsset' => $asset->uuid], false)
                : $this->questionPreviewUrl($asset, $locale));

        return response()->json([
            'data' => [
                'media_uuid' => (string) $asset->uuid,
                'state' => $previewUrl === '' ? 'processing' : 'ready',
                'preview_url' => $previewUrl,
            ],
        ]);
    }

    public function destroyTemporaryMedia(Request $request, string $locale, string $mediaAsset): JsonResponse
    {
        $user = $request->user();
        abort_unless($user && ! $user->isBanned(), 403);
        abort_unless($this->games->deleteTemporaryMedia($user, $mediaAsset), 404);

        return response()->json([
            'message' => __('games.draft_clear'),
        ]);
    }

    public function questionImage(Request $request, string $locale): StreamedResponse|RedirectResponse
    {
        $payload = $this->decodeQuestionImageToken(QueryParam::string($request, 'token'));
        abort_unless($payload !== null, 404);

        $asset = MediaAsset::query()
            ->whereKey($payload['media'])
            ->where('kind', $payload['kind'])
            ->firstOrFail();

        if ($asset->kind === GameContentService::TEMP_QUESTION_IMAGE_KIND) {
            $user = $request->user();

            abort_unless($user && (int) $asset->user_id === (int) $user->getKey(), 403);
            if (MediaAssetUrl::isCdnBacked($asset)) {
                $url = MediaAssetUrl::cdnPreviewUrl($asset);

                abort_unless($url !== null, 404);

                return redirect()->away($url, 302, [
                    'Cache-Control' => 'private, no-store',
                    'X-Content-Type-Options' => 'nosniff',
                    'X-Robots-Tag' => 'noindex, nofollow, noimageindex',
                ]);
            }

            abort_unless(Storage::disk($asset->disk ?? 'local')->exists($asset->path), 404);

            return Storage::disk($asset->disk ?? 'local')->response(
                $asset->path,
                null,
                [
                    'Cache-Control' => 'private, no-store',
                    'X-Content-Type-Options' => 'nosniff',
                    'X-Robots-Tag' => 'noindex, nofollow, noimageindex',
                ],
            );
        }

        $item = ContentItem::query()
            ->where('media_id', $asset->getKey())
            ->when($payload['set'] !== '', function ($query) use ($payload) {
                $query->whereHas('set', fn ($setQuery) => $setQuery->withTrashed()->where('uuid', $payload['set']));
            })
            ->with(['set' => fn ($query) => $query->withTrashed()])
            ->firstOrFail();

        abort_unless($item->set && ($this->games->canView($request->user(), $item->set)
            || $this->games->lessonContinues($request, $item->set)), 403);

        $cacheControl = $item->set->isPubliclyVisible()
            ? 'public, max-age=86400, immutable'
            : 'private, max-age=3600';

        if (MediaAssetUrl::isCdnBacked($asset)) {
            $url = MediaAssetUrl::cdnPreviewUrl($asset);

            abort_unless($url !== null, 404);

            return redirect()->away($url, 302, [
                'Cache-Control' => $cacheControl,
                'X-Content-Type-Options' => 'nosniff',
                'X-Robots-Tag' => 'noindex, nofollow, noimageindex',
            ]);
        }

        abort_unless(Storage::disk($asset->disk ?? 'local')->exists($asset->path), 404);

        return Storage::disk($asset->disk ?? 'local')->response(
            $asset->path,
            null,
            [
                'Cache-Control' => $cacheControl,
                'X-Content-Type-Options' => 'nosniff',
                'X-Robots-Tag' => 'noindex, nofollow, noimageindex',
            ],
        );
    }

    public function temporaryCoverImage(Request $request, string $locale, string $mediaAsset): StreamedResponse|RedirectResponse
    {
        $identifier = MediaIdentifier::normalize($mediaAsset);
        abort_unless($identifier !== null, 404);

        $asset = MediaIdentifier::scope(
            MediaAsset::query()->where('kind', GameContentService::TEMP_COVER_IMAGE_KIND),
            $identifier,
        )->firstOrFail();

        $user = $request->user();
        abort_unless($user && (int) $asset->user_id === (int) $user->getKey(), 403);
        if (MediaAssetUrl::isCdnBacked($asset)) {
            $url = MediaAssetUrl::cdnPreviewUrl($asset);

            abort_unless($url !== null, 404);

            return redirect()->away($url, 302, [
                'Cache-Control' => 'private, no-store',
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        abort_unless(Storage::disk($asset->disk ?? 'local')->exists($asset->path), 404);

        return Storage::disk($asset->disk ?? 'local')->response(
            $asset->path,
            null,
            ['Cache-Control' => 'private, no-store'],
        );
    }

    public function coverImage(Request $request, string $locale, ContentSet $contentSet): StreamedResponse|RedirectResponse
    {
        abort_unless($this->games->canView($request->user(), $contentSet), 403);

        $contentSet->loadMissing('coverMedia');
        abort_unless($contentSet->coverMedia !== null, 404);

        $cacheControl = $contentSet->isPubliclyVisible()
            ? 'public, max-age=86400, immutable'
            : 'private, max-age=3600';

        if (MediaAssetUrl::isCdnBacked($contentSet->coverMedia)) {
            $url = QueryParam::string($request, 'size') === 'card'
                ? (MediaAssetUrl::cdnVariantUrl($contentSet->coverMedia, 'medium') ?? MediaAssetUrl::cdnPreviewUrl($contentSet->coverMedia))
                : MediaAssetUrl::cdnPreviewUrl($contentSet->coverMedia);

            abort_unless($url !== null, 404);

            return redirect()->away($url, 302, [
                'Cache-Control' => $cacheControl,
                'X-Content-Type-Options' => 'nosniff',
            ]);
        }

        abort_unless(Storage::disk($contentSet->coverMedia->disk ?? 'local')->exists($contentSet->coverMedia->path), 404);

        return Storage::disk($contentSet->coverMedia->disk ?? 'local')->response(
            $contentSet->coverMedia->path,
            null,
            ['Cache-Control' => $cacheControl],
        );
    }

    // ── private helpers ───────────────────────────────────────────────────────

    private function questionPreviewUrl(MediaAsset $asset, string $locale): string
    {
        return MediaAssetUrl::isCdnBacked($asset)
            ? (MediaAssetUrl::cdnPreviewUrl($asset) ?? '')
            : ($this->games->questionImageUrl($asset, locale: $locale) ?? '');
    }

    /**
     * The lease outlives the CDN read it guards, or a slow read would let the lock lapse and the
     * waiters would each spend a call of their own.
     */
    public static function stateLockSeconds(): int
    {
        return (int) config('edugames.media.cdn.timeout', 60) + 5;
    }

    /**
     * An upload the CDN has not finished answers `202`: the bytes are stored, but nothing may
     * be rendered or saved until the state is known.
     */
    private function uploadedImageResponse(MediaAsset $asset, string $previewUrl): JsonResponse
    {
        if ($previewUrl === '') {
            return response()->json([
                'data' => [
                    'media_uuid' => (string) $asset->uuid,
                    'original_name' => (string) $asset->original_name,
                    'state' => 'processing',
                ],
            ], 202);
        }

        return response()->json([
            'data' => [...$this->uploadResponseData($asset, $previewUrl), 'state' => 'ready'],
        ]);
    }

    private function refusedUploadResponse(CdnMediaRefused $exception): JsonResponse
    {
        $message = $this->refusalMessage($exception->reason, $exception->reference());

        return response()->json([
            'message' => $message,
            'errors' => ['image' => [$message]],
            'reference' => $exception->reference(),
        ], 422);
    }

    private function refusalMessage(string $reason, ?string $reference): string
    {
        return CdnMediaRefused::messageFor($reason, $reference);
    }

    /**
     * @return array<string, mixed>
     */
    private function uploadResponseData(MediaAsset $asset, string $previewUrl): array
    {
        return [
            'media_uuid' => (string) $asset->uuid,
            'original_name' => (string) $asset->original_name,
            'preview_url' => $previewUrl,
        ];
    }

    /**
     * `replace_media_id` is a deprecated draft-compat fallback: a stale bundle or a
     * builder draft saved before the uuid switch may still post the integer key.
     * Removable once the 14-day draft window has elapsed post-deploy.
     *
     * @return array<string, mixed>
     */
    private function replaceMediaRules(): array
    {
        return [
            'replace_media_uuid' => ['nullable', 'string', 'uuid', 'exists:media_assets,uuid'],
            'replace_media_id' => ['nullable', 'integer', 'exists:media_assets,id'],
        ];
    }

    /**
     * @param  array<string, mixed>  $validated
     */
    private function replaceMediaIdentifier(array $validated): int|string|null
    {
        return MediaIdentifier::fromInput($validated, 'replace_media_uuid', 'replace_media_id');
    }

    /**
     * @param  array<string, mixed>  $additionalRules
     * @return array<string, mixed>|JsonResponse
     */
    private function validateImageUploadPayload(
        Request $request,
        int $maxKb,
        array $mimetypes,
        int $maxWidth,
        int $maxHeight,
        array $additionalRules = [],
    ): array|JsonResponse {
        $file = $request->file('image');

        if ($file instanceof UploadedFile && ! $file->isValid()) {
            return $this->imageUploadErrorResponse($this->failedImageUploadMessage($file, $maxKb));
        }

        $validator = Validator::make(
            $request->all(),
            [
                'image' => $this->imageUploadRules($maxKb, $mimetypes, $maxWidth, $maxHeight),
                ...$additionalRules,
            ],
            $this->imageUploadValidationMessages($maxKb),
        );

        if ($validator->fails()) {
            return $this->imageUploadErrorResponse(
                (string) ($validator->errors()->first('image') ?: $validator->errors()->first()),
            );
        }

        return $validator->validated();
    }

    /**
     * A CDN 4xx means the file itself was rejected (already logged upstream);
     * anything else is a temporary outage the client may retry.
     */
    private function cdnUploadFailureResponse(RuntimeException $e): JsonResponse
    {
        $previous = $e->getPrevious();

        if ($previous instanceof CdnMediaException && $previous->isClientRejection()) {
            return $this->imageUploadErrorResponse(__('uploads.image_upload_failed'));
        }

        return response()->json([
            'message' => __('uploads.image_upload_failed'),
        ], 503);
    }

    private function imageUploadErrorResponse(string $message): JsonResponse
    {
        return response()->json([
            'message' => $message,
            'errors' => [
                'image' => [$message],
            ],
        ], 422);
    }

    private function failedImageUploadMessage(UploadedFile $file, int $maxKb): string
    {
        return match ($file->getError()) {
            UPLOAD_ERR_INI_SIZE, UPLOAD_ERR_FORM_SIZE => __('uploads.image_too_large', [
                'max' => $this->imageUploadSizeLabel($maxKb),
            ]),
            default => __('uploads.image_upload_failed'),
        };
    }

    /**
     * @return array<string, string>
     */
    private function imageUploadValidationMessages(int $maxKb): array
    {
        $sizeLabel = $this->imageUploadSizeLabel($maxKb);

        return [
            'image.file' => __('uploads.image_upload_failed'),
            'image.image' => __('uploads.image_invalid_type'),
            'image.max' => __('uploads.image_too_large', ['max' => $sizeLabel]),
            'image.mimetypes' => __('uploads.image_invalid_type'),
            'image.required' => __('uploads.image_upload_failed'),
            'image.uploaded' => __('uploads.image_upload_failed'),
        ];
    }

    private function imageUploadSizeLabel(int $maxKb): string
    {
        if ($maxKb >= 1024 && $maxKb % 1024 === 0) {
            return ((string) ($maxKb / 1024)).' MB';
        }

        return ((string) $maxKb).' KB';
    }

    private function decodeQuestionImageToken(string $token): ?array
    {
        if ($token === '') {
            return null;
        }

        try {
            $payload = json_decode(Crypt::decryptString($token), true, 512, JSON_THROW_ON_ERROR);
        } catch (\Throwable) {
            return null;
        }

        $mediaId = (int) data_get($payload, 'media', 0);
        $kind = trim((string) data_get($payload, 'kind', ''));
        $setUuid = trim((string) data_get($payload, 'set', ''));

        if ($mediaId <= 0 || ! in_array($kind, [
            GameContentService::QUESTION_IMAGE_KIND,
            GameContentService::TEMP_QUESTION_IMAGE_KIND,
        ], true)) {
            return null;
        }

        return [
            'media' => $mediaId,
            'kind' => $kind,
            'set' => $setUuid,
        ];
    }

    private function imageUploadRules(int $maxKb, array $mimetypes, int $maxWidth, int $maxHeight): array
    {
        return UploadPolicy::imageRules(
            maxKb: $maxKb,
            mimetypes: $mimetypes,
            maxWidth: $maxWidth,
            maxHeight: $maxHeight,
            required: true,
        );
    }
}
