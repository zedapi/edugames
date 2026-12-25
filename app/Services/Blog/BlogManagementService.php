<?php

namespace App\Services\Blog;

use App\Jobs\DeleteMediaAsset;
use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Media\CdnMediaRefused;
use App\Services\Media\ImageUploadService;
use App\Services\Media\MediaUploadService;
use App\Support\TextEncoding;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class BlogManagementService
{
    private const IMAGE_DISK = 'public';

    public function __construct(
        private readonly BlogContentSanitizer $sanitizer,
        private readonly MediaUploadService $mediaUploads,
        private readonly ImageUploadService $imageUploads,
    ) {}

    public function createCategory(User $actor, array $data): BlogCategory
    {
        return DB::transaction(function () use ($actor, $data) {
            $asset = $this->createImageAsset($actor, $data['image'] ?? null, 'blog-category');

            return BlogCategory::query()->create([
                'public_id' => (string) Str::ulid(),
                'translation_key' => $data['translation_key'] ?? (string) Str::ulid(),
                'created_by_id' => $actor->getKey(),
                'locale' => $data['locale'],
                'title' => TextEncoding::normalize($data['title']),
                'slug' => $data['slug'],
                'description' => TextEncoding::normalize($data['description'] ?? null) ?: null,
                'image_media_id' => $asset?->getKey(),
                'sort_order' => (int) ($data['sort_order'] ?? 0),
                'is_active' => (bool) ($data['is_active'] ?? true),
            ]);
        });
    }

    public function updateCategory(BlogCategory $category, User $actor, array $data): BlogCategory
    {
        return DB::transaction(function () use ($category, $actor, $data) {
            $oldAssetId = (int) ($category->image_media_id ?? 0);
            // A file input with no file chosen still posts the key with a null value, so
            // "key present" cannot mean "cleared" — removal needs its own explicit flag.
            $removeImage = filter_var($data['remove_image'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $asset = ($data['image'] ?? null) instanceof UploadedFile
                ? $this->createImageAsset($actor, $data['image'], 'blog-category')
                : null;

            $category->forceFill([
                'locale' => $data['locale'],
                'title' => TextEncoding::normalize($data['title']),
                'slug' => $data['slug'],
                'description' => TextEncoding::normalize($data['description'] ?? null) ?: null,
                'image_media_id' => $asset?->getKey() ?? ($removeImage ? null : $category->image_media_id),
                'sort_order' => (int) ($data['sort_order'] ?? 0),
                'is_active' => (bool) ($data['is_active'] ?? false),
            ])->save();

            // Also fires on an explicit removal: the replaced asset is orphaned whether a
            // new file arrived or not.
            if (($asset || $removeImage) && $oldAssetId > 0 && $oldAssetId !== (int) $asset?->getKey()) {
                DB::afterCommit(static fn () => DeleteMediaAsset::dispatchSync($oldAssetId));
            }

            return $category->fresh(['image']) ?? $category;
        });
    }

    public function deleteCategory(BlogCategory $category): void
    {
        $this->guardCategoryHasNoPosts($category);

        $category->delete();
    }

    public function forceDeleteCategory(BlogCategory $category): void
    {
        $this->guardCategoryHasNoPosts($category);
        $this->guardCategoryHasNoTrashedPosts($category);

        DB::transaction(function () use ($category) {
            $assetId = (int) ($category->image_media_id ?? 0);

            $category->forceDelete();

            if ($assetId > 0) {
                DB::afterCommit(static fn () => DeleteMediaAsset::dispatchSync($assetId));
            }
        });
    }

    public function createPost(User $actor, array $data): BlogPost
    {
        return DB::transaction(function () use ($actor, $data) {
            $content = $this->sanitizeContent($data['content'] ?? '');
            $title = TextEncoding::normalize($data['title']) ?? '';
            $excerpt = TextEncoding::normalize($data['excerpt'] ?? '') ?? '';
            $metaTitle = TextEncoding::normalize($data['meta_title'] ?? '') ?? '';
            $metaDescription = TextEncoding::normalize($data['meta_description'] ?? '') ?? '';
            $asset = $this->createImageAsset($actor, $data['cover_image'] ?? null, 'blog-cover');
            $publishedAt = $this->resolvePublishedAt($data);

            return BlogPost::query()->create([
                'public_id' => (string) Str::ulid(),
                'translation_key' => $data['translation_key'] ?? (string) Str::ulid(),
                'author_id' => $actor->getKey(),
                'category_id' => $data['category_id'] ?? null,
                'locale' => $data['locale'],
                'title' => $title,
                'slug' => $data['slug'],
                'excerpt' => $this->resolveExcerpt($excerpt, $content),
                'content' => $content,
                'cover_image_media_id' => $asset?->getKey(),
                'views_count' => 0,
                'is_featured' => (bool) ($data['is_featured'] ?? false),
                'is_published' => (bool) ($data['is_published'] ?? false),
                'published_at' => $publishedAt,
                'meta_title' => $this->resolveMetaTitle($metaTitle, $title),
                'meta_description' => $this->resolveMetaDescription($metaDescription, $excerpt, $content),
                'reading_time_minutes' => $this->readingTime($content),
            ]);
        });
    }

    public function updatePost(BlogPost $post, User $actor, array $data): BlogPost
    {
        return DB::transaction(function () use ($post, $actor, $data) {
            $content = $this->sanitizeContent($data['content'] ?? '');
            $title = TextEncoding::normalize($data['title']) ?? '';
            $excerpt = TextEncoding::normalize($data['excerpt'] ?? '') ?? '';
            $metaTitle = TextEncoding::normalize($data['meta_title'] ?? '') ?? '';
            $metaDescription = TextEncoding::normalize($data['meta_description'] ?? '') ?? '';
            $oldAssetId = (int) ($post->cover_image_media_id ?? 0);
            // A file input with no file chosen still posts the key with a null value, so
            // "key present" cannot mean "cleared" — removal needs its own explicit flag.
            $removeCover = filter_var($data['remove_cover_image'] ?? false, FILTER_VALIDATE_BOOLEAN);
            $asset = ($data['cover_image'] ?? null) instanceof UploadedFile
                ? $this->createImageAsset($actor, $data['cover_image'], 'blog-cover')
                : null;

            $post->forceFill([
                'category_id' => $data['category_id'] ?? null,
                'locale' => $data['locale'],
                'title' => $title,
                'slug' => $data['slug'],
                'excerpt' => $this->resolveExcerpt($excerpt, $content),
                'content' => $content,
                'cover_image_media_id' => $asset?->getKey() ?? ($removeCover ? null : $post->cover_image_media_id),
                'is_featured' => (bool) ($data['is_featured'] ?? false),
                'is_published' => (bool) ($data['is_published'] ?? false),
                'published_at' => $this->resolvePublishedAt($data),
                'meta_title' => $this->resolveMetaTitle($metaTitle, $title),
                'meta_description' => $this->resolveMetaDescription($metaDescription, $excerpt, $content),
                'reading_time_minutes' => $this->readingTime($content),
            ])->save();

            // Also fires on an explicit removal: the replaced asset is orphaned whether a
            // new file arrived or not.
            if (($asset || $removeCover) && $oldAssetId > 0 && $oldAssetId !== (int) $asset?->getKey()) {
                DB::afterCommit(static fn () => DeleteMediaAsset::dispatchSync($oldAssetId));
            }

            return $post->fresh(['category', 'coverImage', 'author']) ?? $post;
        });
    }

    public function deletePost(BlogPost $post): void
    {
        $post->delete();
    }

    public function forceDeletePost(BlogPost $post): void
    {
        DB::transaction(function () use ($post) {
            $assetId = (int) ($post->cover_image_media_id ?? 0);

            $post->forceDelete();

            if ($assetId > 0) {
                DB::afterCommit(static fn () => DeleteMediaAsset::dispatchSync($assetId));
            }
        });
    }

    private function guardCategoryHasNoPosts(BlogCategory $category): void
    {
        if ($category->posts()->exists()) {
            throw ValidationException::withMessages([
                'category' => __('blog.category_delete_blocked'),
            ]);
        }
    }

    private function guardCategoryHasNoTrashedPosts(BlogCategory $category): void
    {
        if ($category->posts()->onlyTrashed()->exists()) {
            throw ValidationException::withMessages([
                'category' => __('blog.category_purge_blocked'),
            ]);
        }
    }

    private function discardOnRollBack(MediaAsset $asset): MediaAsset
    {
        DB::afterRollBack(function () use ($asset): void {
            try {
                $this->mediaUploads->deleteAssetFile($asset);
            } catch (\Throwable $exception) {
                report($exception);
            }
        });

        return $asset;
    }

    private function createImageAsset(User $actor, ?UploadedFile $file, string $kind): ?MediaAsset
    {
        if (! $file instanceof UploadedFile) {
            return null;
        }

        try {
            return $this->discardOnRollBack($this->imageUploads->storeUploadedImage(
                refuseUnusable: true,
                user: $actor,
                file: $file,
                kind: $kind,
                visibility: 'public',
                localStore: function (array $image) use ($actor, $kind): MediaAsset {
                    $path = sprintf(
                        'blog/%s/%s.%s',
                        $kind,
                        (string) Str::ulid(),
                        $image['extension']
                    );

                    $stored = Storage::disk(self::IMAGE_DISK)->put($path, $image['binary']);

                    if (! $stored) {
                        throw ValidationException::withMessages([
                            'image' => __('blog.image_upload_failed'),
                        ]);
                    }

                    return MediaAsset::query()->create([
                        'user_id' => $actor->getKey(),
                        'disk' => self::IMAGE_DISK,
                        'path' => $path,
                        'original_name' => $image['original_name'],
                        'mime_type' => $image['mime_type'],
                        'size_bytes' => $image['size_bytes'],
                        'kind' => $kind,
                        'metadata' => $image['metadata'],
                    ]);
                },
            ));
        } catch (CdnMediaRefused $e) {
            throw ValidationException::withMessages(['image' => $e->userMessage()]);
        } catch (\RuntimeException) {
            throw ValidationException::withMessages([
                'image' => __('blog.image_upload_failed'),
            ]);
        }
    }

    private function sanitizeContent(string $content): string
    {
        $content = $this->sanitizer->sanitize($content);

        if ($content === '') {
            throw ValidationException::withMessages([
                'content' => __('blog.content_required'),
            ]);
        }

        return $content;
    }

    private function resolvePublishedAt(array $data): ?string
    {
        if (! ($data['is_published'] ?? false)) {
            return null;
        }

        $value = $data['published_at'] ?? null;

        return $value ? (string) $value : now()->toDateTimeString();
    }

    private function resolveExcerpt(string $excerpt, string $content): string
    {
        $excerpt = trim($excerpt);

        if ($excerpt !== '') {
            return $excerpt;
        }

        return Str::limit(trim(preg_replace('/\s+/u', ' ', strip_tags($content)) ?: ''), 220, '...');
    }

    private function resolveMetaTitle(string $metaTitle, string $title): ?string
    {
        $metaTitle = trim($metaTitle);

        return $metaTitle !== '' ? $metaTitle : Str::limit($title, 180, '');
    }

    private function resolveMetaDescription(string $metaDescription, string $excerpt, string $content): ?string
    {
        $metaDescription = trim($metaDescription);

        if ($metaDescription !== '') {
            return $metaDescription;
        }

        return Str::limit(trim($excerpt) ?: trim(preg_replace('/\s+/u', ' ', strip_tags($content)) ?: ''), 320, '');
    }

    private function readingTime(string $content): int
    {
        preg_match_all('/[\pL\pN\']+/u', strip_tags($content), $matches);

        return max(1, (int) ceil(count($matches[0] ?? []) / 200));
    }
}
