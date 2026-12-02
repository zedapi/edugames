<?php

namespace App\Http\Controllers;

use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\ContentItem;
use App\Models\ContentItemOption;
use App\Models\ContentSet;
use App\Models\LibraryBook;
use App\Models\MediaAsset;
use App\Models\OnlineQuizQuestion;
use App\Models\OnlineQuizSubject;
use App\Models\User;
use App\Services\Games\GameContentService;
use App\Services\Games\OnlineQuizService;
use App\Services\Library\LibraryAccessService;
use App\Services\Library\LibraryBookManagementService;
use App\Services\Library\LibraryCoverUrlService;
use App\Services\Media\CdnMediaClient;
use App\Support\CdnAssetMetadata;
use App\Support\LibrarySupport;
use App\Support\MediaAssetUrl;
use App\Support\QueryParam;
use Illuminate\Contracts\Cache\LockTimeoutException;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use League\Flysystem\PathTraversalDetected;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpFoundation\StreamedResponse;
use Throwable;

class MediaImageController extends Controller
{
    private const ROOM_GRANT_URL_CACHE_SECONDS = 300;

    // Twice the window, because the CDN snaps `exp` down to it and one window can come back dead
    private const ROOM_GRANT_URL_TTL_SECONDS = self::ROOM_GRANT_URL_CACHE_SECONDS * 2;

    private const ROOM_GRANT_FAILURE_CACHE_SECONDS = 30;

    public function __construct(
        private readonly GameContentService $games,
        private readonly CdnMediaClient $cdnMedia,
        private readonly OnlineQuizService $onlineQuiz,
    ) {}

    /**
     * A live room's participants never pass the owner-or-public test, and the room exists only in
     * the realtime server's memory, so membership cannot be read here. The realtime server signs a
     * grant naming the one subject whose room it serves, and it opens nothing the subject does not
     * already hold.
     */
    private function roomGrantAdmits(Request $request, iterable $subjectIds): bool
    {
        $granted = $this->onlineQuiz->roomMediaGrantSubjectId(QueryParam::nullable($request, 'g'));

        if ($granted === null) {
            return false;
        }

        foreach ($subjectIds as $subjectId) {
            if ((int) $subjectId === $granted) {
                return true;
            }
        }

        return false;
    }

    public function show(Request $request, string $locale, MediaAsset $mediaAsset): Response
    {
        return match ((string) $mediaAsset->kind) {
            'avatar' => $this->serveAsset($request, $mediaAsset, 'public, max-age=31536000, immutable'),
            GameContentService::TEMP_QUESTION_IMAGE_KIND,
            GameContentService::TEMP_COVER_IMAGE_KIND => $this->serveOwnedTemporaryAsset($request, $mediaAsset),
            GameContentService::QUESTION_IMAGE_KIND,
            'online-quiz-question-image' => $this->serveQuestionImage($request, $mediaAsset),
            GameContentService::COVER_IMAGE_KIND => $this->serveCoverImage($request, $mediaAsset),
            'blog-category' => $this->serveBlogCategoryImage($request, $mediaAsset),
            'blog-cover' => $this->serveBlogCoverImage($request, $mediaAsset),
            LibraryBookManagementService::COVER_KIND => $this->serveLibraryCoverImage($request, $mediaAsset),
            default => abort(404),
        };
    }

    private function serveOwnedTemporaryAsset(Request $request, MediaAsset $mediaAsset): Response
    {
        $user = $request->user();

        abort_unless($user && (int) $mediaAsset->user_id === (int) $user->getKey(), 404);

        return $this->serveAsset($request, $mediaAsset, 'private, no-store');
    }

    private function serveQuestionImage(Request $request, MediaAsset $mediaAsset): Response
    {
        $assetId = $mediaAsset->getKey();

        // Any holder the viewer may see grants access; every holder model drops this key on write.
        $holders = Cache::remember(MediaAsset::questionImageReferenceCacheKey($assetId), 300, static function () use ($assetId): array {
            $setIds = ContentItem::query()
                ->where('media_id', $assetId)
                ->distinct()
                ->pluck('set_id')
                ->merge(
                    ContentItemOption::query()
                        ->where('content_item_options.media_id', $assetId)
                        ->join('content_items', 'content_items.id', '=', 'content_item_options.item_id')
                        ->distinct()
                        ->pluck('content_items.set_id'),
                );

            return [
                'sets' => $setIds->map(static fn ($id): int => (int) $id)->unique()->values()->all(),
                'quizzes' => OnlineQuizQuestion::query()
                    ->where('image_media_id', $assetId)
                    ->distinct()
                    ->pluck('subject_id')
                    ->map(static fn ($id): int => (int) $id)
                    ->all(),
            ];
        });

        $user = $request->user();

        $sets = $holders['sets'] === []
            ? collect()
            : ContentSet::withTrashed()
                ->whereIn('id', $holders['sets'])
                ->get()
                ->filter(fn (ContentSet $set): bool => $this->games->canView($user, $set));

        if ($sets->isNotEmpty()) {
            $isPublic = $sets->contains(fn (ContentSet $set): bool => $set->visibility === GameContentService::VISIBILITY_PUBLIC);

            return $this->serveAsset(
                $request,
                $mediaAsset,
                $isPublic ? 'public, max-age=86400, immutable' : 'private, max-age=3600',
            );
        }

        $subjects = $holders['quizzes'] === []
            ? collect()
            : OnlineQuizSubject::query()
                ->whereIn('id', $holders['quizzes'])
                ->get()
                ->filter(fn (OnlineQuizSubject $subject): bool => ($user && (int) $subject->user_id === (int) $user->getKey())
                    || (string) $subject->visibility === GameContentService::VISIBILITY_PUBLIC);

        $admittedByRoomGrant = $subjects->isEmpty();

        abort_if($admittedByRoomGrant && ! $this->roomGrantAdmits($request, $holders['quizzes']), 404);

        $isPublic = $subjects->contains(fn (OnlineQuizSubject $subject): bool => (string) $subject->visibility === GameContentService::VISIBILITY_PUBLIC);

        return $this->serveAsset(
            $request,
            $mediaAsset,
            $isPublic ? 'public, max-age=86400, immutable' : 'private, max-age=3600',
            $admittedByRoomGrant,
        );
    }

    private function serveCoverImage(Request $request, MediaAsset $mediaAsset): Response
    {
        $set = ContentSet::query()
            ->withTrashed()
            ->where('cover_media_id', $mediaAsset->getKey())
            ->first();

        if ($set) {
            abort_unless($this->games->canView($request->user(), $set), 404);

            $cacheControl = $set->visibility === GameContentService::VISIBILITY_PUBLIC
                ? 'public, max-age=86400, immutable'
                : 'private, max-age=3600';

            return $this->serveAsset($request, $mediaAsset, $cacheControl);
        }

        $subject = OnlineQuizSubject::query()
            ->where('cover_media_id', $mediaAsset->getKey())
            ->firstOrFail();

        $user = $request->user();
        $canManage = $user && (int) $subject->user_id === (int) $user->getKey();
        $isPublic = (string) $subject->visibility === GameContentService::VISIBILITY_PUBLIC;

        $admittedByRoomGrant = ! $canManage && ! $isPublic;

        abort_unless($canManage || $isPublic || $this->roomGrantAdmits($request, [$subject->getKey()]), 404);

        $cacheControl = $isPublic
            ? 'public, max-age=86400, immutable'
            : 'private, max-age=3600';

        return $this->serveAsset($request, $mediaAsset, $cacheControl, $admittedByRoomGrant);
    }

    private function serveBlogCategoryImage(Request $request, MediaAsset $mediaAsset): Response
    {
        $category = BlogCategory::query()
            ->withTrashed()
            ->where('image_media_id', $mediaAsset->getKey())
            ->firstOrFail();

        $canManage = $request->user()?->can('manage-blog') ?? false;
        $isPublic = $category->is_active
            && $category->posts()->published()->exists();

        abort_unless($canManage || $isPublic, 404);

        return $this->serveAsset(
            $request,
            $mediaAsset,
            $isPublic ? 'public, max-age=86400, immutable' : 'private, max-age=3600',
        );
    }

    private function serveBlogCoverImage(Request $request, MediaAsset $mediaAsset): Response
    {
        $post = BlogPost::query()
            ->withTrashed()
            ->where('cover_image_media_id', $mediaAsset->getKey())
            ->firstOrFail();

        $canManage = $request->user()?->can('manage-blog') ?? false;
        $isPublic = $post->publicationState() === 'published';

        abort_unless($canManage || $isPublic, 404);

        return $this->serveAsset(
            $request,
            $mediaAsset,
            $isPublic ? 'public, max-age=86400, immutable' : 'private, max-age=3600',
        );
    }

    /**
     * Library covers upload CDN-private, so they carry no `preview_url` and the CDN branch
     * of `serveAsset()` cannot resolve one — it is the reason both cover paths render
     * through a minted URL instead. A link preview crawler cannot use those: it fetches
     * long after any mint has expired, so the `og:image` tag needs a stable same-origin
     * address and this is it. The bytes are the ones the catalogue already shows a guest.
     */
    private function serveLibraryCoverImage(Request $request, MediaAsset $mediaAsset): Response
    {
        abort_unless(LibrarySupport::isEnabled(), 404);

        // Trashed books are excluded by the model's own scope, so a withdrawn book's cover
        // stops resolving here rather than needing a second condition.
        $book = LibraryBook::query()
            ->where('cover_media_id', $mediaAsset->getKey())
            ->first();

        $canManage = app(LibraryAccessService::class)->canManage($request->user());

        abort_unless($book instanceof LibraryBook && ($canManage || $book->isPublished()), 404);

        $url = app(LibraryCoverUrlService::class)->forAsset($mediaAsset);

        abort_unless($url !== null, 404);

        return redirect()->away($url, 302, [
            // Below the mint's own window, so unpublishing takes effect at the origin
            // within a minute rather than at the end of a shared cache entry.
            'Cache-Control' => 'public, max-age=60',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow, noimageindex',
        ]);
    }

    private function serveAsset(Request $request, MediaAsset $mediaAsset, string $cacheControl, bool $admittedByRoomGrant = false): StreamedResponse|RedirectResponse
    {
        if (MediaAssetUrl::isCdnBacked($mediaAsset)) {
            // A quiz image is stored CDN-public, so its `preview_url` is permanent and unsigned
            $url = $admittedByRoomGrant
                ? $this->signedRoomGrantUrl($mediaAsset)
                : $this->cdnPreviewUrl($mediaAsset);

            abort_unless($url !== null, 404);

            return redirect()->away($url, 302, [
                // The redirect outlives no minted url: this is the least life one is handed out with
                'Cache-Control' => $admittedByRoomGrant
                    ? 'private, max-age='.CdnMediaClient::CACHE_MARGIN_SECONDS
                    : $cacheControl,
                'X-Content-Type-Options' => 'nosniff',
                'X-Robots-Tag' => 'noindex, nofollow, noimageindex',
            ]);
        }

        try {
            abort_unless(Storage::disk($mediaAsset->disk)->exists($mediaAsset->path), 404);

            $mimeType = $mediaAsset->mime_type ?: 'application/octet-stream';

            $response = Storage::disk($mediaAsset->disk)->response(
                $mediaAsset->path,
                null,
                [
                    'Cache-Control' => $cacheControl,
                    'Content-Type' => $mimeType,
                    'X-Content-Type-Options' => 'nosniff',
                    'X-Robots-Tag' => 'noindex, nofollow, noimageindex',
                ],
                // SVG can carry inline scripts. It can no longer enter the media
                // pipeline, but any legacy row must never render inline on our origin.
                $this->isSvg($mimeType) ? 'attachment' : 'inline',
            );

            // Callers have already authorized this asset, so revalidation here can
            // only turn an authorized 200 into an authorized 304.
            $this->applyCacheValidators($request, $response, $mediaAsset);

            return $response;
        } catch (PathTraversalDetected) {
            abort(404);
        }
    }

    /**
     * Lets a client revalidate with If-None-Match / If-Modified-Since instead of
     * re-downloading the whole file once max-age expires.
     */
    private function applyCacheValidators(Request $request, StreamedResponse $response, MediaAsset $mediaAsset): void
    {
        $updatedAt = $mediaAsset->updated_at;

        // Stored files are immutable per asset row (UUID paths, never rewritten),
        // so identity + last write + size is a sound strong validator.
        $response->setEtag(sha1(implode('|', [
            (string) $mediaAsset->uuid,
            (string) ($updatedAt?->getTimestamp() ?? 0),
            (string) $mediaAsset->size_bytes,
        ])));

        if ($updatedAt !== null) {
            $response->setLastModified($updatedAt);
        }

        $response->isNotModified($request);
    }

    private function isSvg(string $mimeType): bool
    {
        return str_contains(strtolower($mimeType), 'svg');
    }

    /**
     * Minted as the asset's owner because the CDN does not require the viewer to be the owner.
     * Without a configured CDN client there is no expiring credential to hand out, and the
     * permanent `preview_url` would outlive the grant, so the read is refused instead.
     */
    private function signedRoomGrantUrl(MediaAsset $mediaAsset): ?string
    {
        if (! MediaAssetUrl::cdnAssetIsServable($mediaAsset) || ! $this->cdnMedia->enabled()) {
            return null;
        }

        $failureKey = 'media.room-grant.unavailable.'.$mediaAsset->getKey();

        if (Cache::get($failureKey) !== null) {
            return null;
        }

        // A reveal is simultaneous for the whole room, so without this every player mints its own
        $lock = Cache::lock('media.room-grant.'.$mediaAsset->getKey().':lock', 15);

        try {
            return $lock->block(2, fn (): ?string => $this->mintRoomGrantUrl($mediaAsset, $failureKey));
        } catch (LockTimeoutException) {
            // The winner's url is shared by now in the common case, and the mint reads it back before
            // asking again; refusing here would blank the room at the one moment it reveals a picture
            return $this->mintRoomGrantUrl($mediaAsset, $failureKey);
        }
    }

    private function mintRoomGrantUrl(MediaAsset $mediaAsset, string $failureKey): ?string
    {
        $owner = new User;
        $owner->forceFill(['id' => (int) $mediaAsset->user_id]);

        try {
            $url = $this->cdnMedia->signedUrl($mediaAsset, $owner, self::ROOM_GRANT_URL_TTL_SECONDS, self::ROOM_GRANT_URL_CACHE_SECONDS);

            // Under a grant the expiry is the whole guard: a url the CDN left unbounded, or one dying
            // before the redirect that points at it, is refused
            return $url !== null && $this->expiresAhead($url) ? $url : null;
        } catch (Throwable $exception) {
            // One room is many viewers; without this each of them would reach the CDN again
            Cache::put($failureKey, true, self::ROOM_GRANT_FAILURE_CACHE_SECONDS);

            Log::warning('media.room_grant.mint_failed', [
                'media_asset_id' => (int) $mediaAsset->getKey(),
                'exception' => $exception::class,
            ]);

            return null;
        }
    }

    private function expiresAhead(string $url): bool
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $query);

        return (int) ($query['exp'] ?? 0) > now()->timestamp + CdnMediaClient::CACHE_MARGIN_SECONDS;
    }

    private function cdnPreviewUrl(MediaAsset $mediaAsset): ?string
    {
        $url = MediaAssetUrl::cdnPreviewUrl($mediaAsset);
        if ($url !== null || ! $this->cdnMedia->enabled()) {
            return $url;
        }

        // Coalesce parallel misses: at most one request per asset talks to the CDN;
        // the cached URL also bridges the gap until the terminating DB write lands.
        $cacheKey = 'media.cdn-preview-url.'.$mediaAsset->getKey();
        $cached = Cache::get($cacheKey);
        if (is_string($cached)) {
            return $cached === '' ? null : $cached;
        }

        $lock = Cache::lock($cacheKey.':lock', 15);

        try {
            return $lock->block(2, fn (): ?string => $this->resolveCdnPreviewUrl($mediaAsset, $cacheKey));
        } catch (LockTimeoutException) {
            $cached = Cache::get($cacheKey);

            return is_string($cached) && $cached !== '' ? $cached : null;
        }
    }

    private function resolveCdnPreviewUrl(MediaAsset $mediaAsset, string $cacheKey): ?string
    {
        try {
            $data = $this->cdnMedia->fetchAsset($mediaAsset);
        } catch (\Throwable $e) {
            report($e);
            // Short negative cache so a failing CDN is not hammered by retries.
            Cache::put($cacheKey, '', now()->addSeconds(30));

            return null;
        }

        $metadata = (array) ($mediaAsset->metadata ?? []);
        $existing = (array) ($metadata['cdn'] ?? []);
        $metadata['cdn'] = array_merge($existing, CdnAssetMetadata::project($data, $existing));

        // Persist metadata after the response is sent — keeps GET idempotent under load
        $assetId = $mediaAsset->getKey();
        $savedMetadata = $metadata;
        app()->terminating(static function () use ($assetId, $savedMetadata): void {
            MediaAsset::find($assetId)?->forceFill(['metadata' => $savedMetadata])->save();
        });

        // Return URL directly from fetched data without waiting for the DB write
        $resolved = MediaAssetUrl::cdnStateIsServable($data['status'] ?? null, $data['scan_status'] ?? null)
            ? MediaAssetUrl::sanitizeCdnUrl($data['preview_url'] ?? null)
            : null;

        Cache::put($cacheKey, (string) $resolved, now()->addMinutes(10));

        return $resolved;
    }
}
