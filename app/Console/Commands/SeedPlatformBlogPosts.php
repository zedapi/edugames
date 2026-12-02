<?php

namespace App\Console\Commands;

use App\Models\BlogCategory;
use App\Models\BlogPost;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Blog\BlogContentSanitizer;
use App\Services\Media\ImageUploadService;
use App\Support\Localization;
use Illuminate\Console\Command;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Str;
use RuntimeException;

/**
 * Content import for the three EduGames.uz platform blog posts (news, payments,
 * features), each translated into uz/ru/en/de/es in
 * database/data/blog-seed/posts.json. Rows are matched by (translation_key,
 * locale) and updated in place rather than duplicated.
 *
 * What a re-run will NOT do: unpublish a post, clear a published_at, reset the
 * featured flag, reassign the author, or bring back a post an editor deleted in
 * the panel. A deleted row is reported and skipped unless --undelete says
 * otherwise — both unique indexes this import writes into
 * (blog_posts.locale+slug, blog_categories.locale+slug) ignore deleted_at, so a
 * deleted row still owns its slug and a blind insert dies on 1062.
 *
 * Reading time is not carried in the JSON: it is computed from the content with
 * the same rule BlogManagementService applies on an admin save, so a later edit
 * in the panel cannot silently change the figure. A "reading_time_minutes" key
 * (per article, or per locale inside a translation) wins when present.
 *
 * Usage:
 *   php artisan blog:seed-platform-posts --author=owner@edugames.uz --dry-run
 *   php artisan blog:seed-platform-posts --author=owner@edugames.uz
 *   php artisan blog:seed-platform-posts --author=owner@edugames.uz --publish
 *
 * Cover images: the JSON carries none, so a row keeps whatever cover it already
 * has and a brand-new row gets none. Set "image_url" per article (or per locale,
 * inside "translations.<locale>.image_url") in the JSON file, or pass
 * --image=KEY=URL (repeatable), e.g.:
 *   --image=edugames-news-2026-10=https://cdn.edugames.uz/f/....webp
 */
class SeedPlatformBlogPosts extends Command
{
    private const CATEGORY_KEY = 'edugames-platform-blog';

    private const TRANSLATION_KEY_MAX = 26;

    private const COVER_MAX_BYTES = 16 * 1024 * 1024;

    protected $signature = 'blog:seed-platform-posts
        {--file= : Path to the posts JSON file (default: database/data/blog-seed/posts.json)}
        {--author= : Required. Existing user email or numeric id to credit as author of new rows}
        {--image=* : Override an article\'s cover image, format KEY=URL}
        {--publish : Publish every imported row (default: new rows stay drafts, existing rows keep their state)}
        {--undelete : Also restore rows that were soft-deleted in the admin panel}
        {--dry-run : Parse and validate only, write nothing}';

    protected $description = 'Import the EduGames.uz news/payments/features blog posts (5 locales each) from the seed JSON file';

    public function handle(ImageUploadService $imageUploads, BlogContentSanitizer $sanitizer): int
    {
        $path = $this->option('file') ?: database_path('data/blog-seed/posts.json');

        if (! is_file($path)) {
            $this->error("Data file not found: {$path}");

            return self::FAILURE;
        }

        $articles = json_decode((string) file_get_contents($path), true);

        if (! is_array($articles)) {
            $this->error('Data file is not valid JSON.');

            return self::FAILURE;
        }

        $authorInput = (string) $this->option('author');

        if ($authorInput === '') {
            $this->error('Pass --author=<email or user id> — an existing EduGames.uz account to credit as the post author.');

            return self::FAILURE;
        }

        $author = ctype_digit($authorInput)
            ? User::query()->find((int) $authorInput)
            : User::query()->where('email', $authorInput)->first();

        if (! $author) {
            $this->error("No user found for --author={$authorInput}.");

            return self::FAILURE;
        }

        $errors = $this->validateArticles($articles);

        if ($errors !== []) {
            foreach ($errors as $error) {
                $this->error($error);
            }

            $this->error(count($errors).' problem(s) in the data file — nothing was written.');

            return self::FAILURE;
        }

        $imageOverrides = [];
        foreach ((array) $this->option('image') as $pair) {
            [$key, $url] = array_pad(explode('=', (string) $pair, 2), 2, null);
            if ($key && $url) {
                $imageOverrides[$key] = $url;
            }
        }

        $dryRun = (bool) $this->option('dry-run');
        $publish = (bool) $this->option('publish');
        $undelete = (bool) $this->option('undelete');

        $coverCache = [];
        $savedCount = 0;
        $publishedCount = 0;
        $skippedTrashed = [];

        foreach ($articles as $article) {
            $translationKey = (string) $article['key'];
            $groupImageUrl = $imageOverrides[$translationKey] ?? ($article['image_url'] ?? null);
            $articleReadingTime = isset($article['reading_time_minutes'])
                ? (int) $article['reading_time_minutes']
                : null;

            $covers = [];
            foreach ($article['translations'] as $locale => $translation) {
                $imageUrl = $translation['image_url'] ?? $groupImageUrl;

                $this->line("- [{$translationKey}] {$locale}: {$translation['title']}");

                if ($dryRun || ! $imageUrl) {
                    continue;
                }

                $cacheKey = $translationKey.'|'.$imageUrl;

                if (! array_key_exists($cacheKey, $coverCache)) {
                    $coverCache[$cacheKey] = $this->downloadCover(
                        $imageUploads,
                        $author,
                        (string) $imageUrl,
                        $translationKey,
                        (string) $locale,
                    );
                }

                $covers[$locale] = $coverCache[$cacheKey];
            }

            if ($dryRun) {
                continue;
            }

            DB::transaction(function () use (
                $article,
                $translationKey,
                $author,
                $sanitizer,
                $covers,
                $publish,
                $undelete,
                $articleReadingTime,
                &$savedCount,
                &$publishedCount,
                &$skippedTrashed,
            ): void {
                $categories = $this->resolveCategories($article['category'], $author, $undelete);

                foreach ($article['translations'] as $locale => $translation) {
                    $locale = (string) $locale;

                    $post = BlogPost::withTrashed()->firstOrNew([
                        'translation_key' => $translationKey,
                        'locale' => $locale,
                    ]);

                    if ($post->exists && $post->trashed() && ! $undelete) {
                        $skippedTrashed[] = "{$translationKey}/{$locale}";

                        continue;
                    }

                    $isNew = ! $post->exists;

                    if ($isNew) {
                        $post->public_id = (string) Str::ulid();
                    }

                    $isPublished = $publish || (bool) $post->is_published;

                    $post->deleted_at = null;

                    $post->forceFill([
                        'author_id' => $isNew ? $author->getKey() : $post->author_id,
                        'category_id' => ($categories[$locale] ?? null)?->getKey(),
                        'title' => $translation['title'],
                        'slug' => $translation['slug'],
                        'excerpt' => $translation['excerpt'],
                        'content' => $sanitizer->sanitize($translation['content']),
                        'cover_image_media_id' => ($covers[$locale] ?? null)?->getKey() ?? $post->cover_image_media_id,
                        'is_featured' => $isNew ? false : (bool) $post->is_featured,
                        'is_published' => $isPublished,
                        'published_at' => $isPublished ? ($post->published_at ?? now()) : null,
                        'meta_title' => $translation['meta_title'] ?? $translation['title'],
                        'meta_description' => $translation['meta_description'] ?? $translation['excerpt'],
                        'reading_time_minutes' => isset($translation['reading_time_minutes'])
                            ? (int) $translation['reading_time_minutes']
                            : ($articleReadingTime ?? $this->readingTime((string) $translation['content'])),
                    ])->save();

                    $savedCount++;
                    $publishedCount += $isPublished ? 1 : 0;
                }
            });
        }

        if ($dryRun) {
            $this->info('Dry run only — the file is valid and nothing was written.');

            return self::SUCCESS;
        }

        $draftCount = $savedCount - $publishedCount;

        $this->info("Saved {$savedCount} blog post rows: {$publishedCount} published, {$draftCount} draft.");

        if ($skippedTrashed !== []) {
            $this->warn('Skipped '.count($skippedTrashed).' row(s) deleted in the admin panel: '.implode(', ', $skippedTrashed));
            $this->comment('Re-run with --undelete to restore them.');
        }

        if ($draftCount > 0) {
            $this->warn("{$draftCount} row(s) are drafts. The posts link to each other, so those links 404 until every locale of every article is published.");
            $this->comment('Publish them from the admin panel, or re-run with --publish.');
        }

        return self::SUCCESS;
    }

    /**
     * Everything the admin form would reject, caught before the first write so a
     * seeded row can always be edited in the panel afterwards.
     *
     * @return list<string>
     */
    private function validateArticles(array $articles): array
    {
        $errors = [];
        $seenSlugs = [];
        $enabled = Localization::enabledLocales();

        foreach ($articles as $index => $article) {
            $label = "article #{$index}";

            if (! is_array($article)) {
                $errors[] = "{$label}: not an object.";

                continue;
            }

            $key = (string) ($article['key'] ?? '');

            if ($key === '') {
                $errors[] = "{$label}: missing \"key\".";

                continue;
            }

            $label = "[{$key}]";

            if (mb_strlen($key) > self::TRANSLATION_KEY_MAX) {
                $errors[] = "{$label}: key is longer than ".self::TRANSLATION_KEY_MAX.' characters.';
            }

            foreach (['category', 'translations'] as $section) {
                if (! isset($article[$section]) || ! is_array($article[$section]) || $article[$section] === []) {
                    $errors[] = "{$label}: \"{$section}\" is missing or empty.";
                }
            }

            foreach ((array) ($article['category'] ?? []) as $locale => $row) {
                $locale = (string) $locale;

                if (! in_array($locale, $enabled, true)) {
                    $errors[] = "{$label} category: \"{$locale}\" is not an enabled site locale.";

                    continue;
                }

                foreach (['title', 'slug'] as $field) {
                    if (! isset($row[$field]) || ! is_string($row[$field]) || trim($row[$field]) === '') {
                        $errors[] = "{$label} category {$locale}: \"{$field}\" is missing.";
                    }
                }

                $errors = array_merge($errors, $this->slugErrors("{$label} category {$locale}", $row['slug'] ?? null));
            }

            foreach ((array) ($article['translations'] ?? []) as $locale => $translation) {
                $locale = (string) $locale;
                $where = "{$label} {$locale}";

                if (! in_array($locale, $enabled, true)) {
                    $errors[] = "{$where}: not an enabled site locale.";

                    continue;
                }

                foreach (['title', 'slug', 'excerpt', 'content'] as $field) {
                    if (! isset($translation[$field]) || ! is_string($translation[$field]) || trim($translation[$field]) === '') {
                        $errors[] = "{$where}: \"{$field}\" is missing.";
                    }
                }

                $errors = array_merge($errors, $this->slugErrors($where, $translation['slug'] ?? null));

                $slugKey = $locale.'|'.($translation['slug'] ?? '');
                if (isset($seenSlugs[$slugKey])) {
                    $errors[] = "{$where}: slug collides with {$seenSlugs[$slugKey]} in the same locale.";
                }
                $seenSlugs[$slugKey] = $where;

                foreach ([
                    'title' => 180,
                    'excerpt' => 600,
                    'meta_title' => 180,
                    'meta_description' => 320,
                ] as $field => $max) {
                    $value = $translation[$field] ?? null;

                    if (is_string($value) && mb_strlen($value) > $max) {
                        $errors[] = "{$where}: \"{$field}\" is ".mb_strlen($value)." characters, the admin form allows {$max}.";
                    }
                }
            }
        }

        return $errors;
    }

    /**
     * @return list<string>
     */
    private function slugErrors(string $where, mixed $slug): array
    {
        if (! is_string($slug) || $slug === '') {
            return [];
        }

        $errors = [];

        if (mb_strlen($slug) > 200) {
            $errors[] = "{$where}: slug is ".mb_strlen($slug).' characters, the admin form allows 200.';
        }

        if (preg_match('/^[a-z0-9]+(?:-[a-z0-9]+)*$/', $slug) !== 1) {
            $errors[] = "{$where}: slug \"{$slug}\" is not lowercase-hyphenated, so the admin form would reject it.";
        }

        return $errors;
    }

    /**
     * The same rule BlogManagementService uses, so an admin save does not
     * silently rewrite the figure this import stored.
     */
    private function readingTime(string $content): int
    {
        preg_match_all('/[\pL\pN\']+/u', strip_tags($content), $matches);

        return max(1, (int) ceil(count($matches[0]) / 200));
    }

    /**
     * @return array<string, BlogCategory|null>
     */
    private function resolveCategories(array $categoryRows, User $author, bool $undelete): array
    {
        $resolved = [];

        foreach ($categoryRows as $locale => $row) {
            $locale = (string) $locale;

            $category = BlogCategory::withTrashed()->firstOrNew([
                'translation_key' => self::CATEGORY_KEY,
                'locale' => $locale,
            ]);

            if ($category->exists && $category->trashed() && ! $undelete) {
                $this->warn("  category {$locale} was deleted in the panel — its posts are imported without a category. Re-run with --undelete to restore it.");
                $resolved[$locale] = null;

                continue;
            }

            $isNew = ! $category->exists;

            if ($isNew) {
                $category->public_id = (string) Str::ulid();
            }

            $category->forceFill([
                'deleted_at' => null,
                'created_by_id' => $isNew ? $author->getKey() : $category->created_by_id,
                'title' => $row['title'],
                'slug' => $row['slug'],
                'description' => $row['description'] ?? null,
                'sort_order' => $category->sort_order ?: 10,
                'is_active' => $isNew ? true : (bool) $category->is_active,
            ])->save();

            $resolved[$locale] = $category;
        }

        return $resolved;
    }

    private function downloadCover(
        ImageUploadService $imageUploads,
        User $author,
        string $url,
        string $translationKey,
        string $locale,
    ): ?MediaAsset {
        if (strtolower((string) parse_url($url, PHP_URL_SCHEME)) !== 'https') {
            $this->warn("  cover skipped ({$url}): only https URLs are fetched.");

            return null;
        }

        try {
            $response = Http::withoutRedirecting()->timeout(30)->get($url);
        } catch (\Throwable $e) {
            $this->warn("  cover download failed ({$url}): ".$e::class);

            return null;
        }

        if (! $response->successful()) {
            $this->warn("  cover download failed ({$url}): HTTP {$response->status()}");

            return null;
        }

        $binary = $response->body();

        if (strlen($binary) > self::COVER_MAX_BYTES) {
            $this->warn("  cover rejected ({$url}): larger than ".(self::COVER_MAX_BYTES >> 20).' MB.');

            return null;
        }

        if (@getimagesizefromstring($binary) === false) {
            $this->warn("  cover rejected ({$url}): the response body is not a readable image.");

            return null;
        }

        $contentType = (string) $response->header('Content-Type');
        $extension = match (true) {
            str_contains($contentType, 'webp') => 'webp',
            str_contains($contentType, 'png') => 'png',
            str_contains($contentType, 'jpeg') || str_contains($contentType, 'jpg') => 'jpg',
            default => pathinfo((string) parse_url($url, PHP_URL_PATH), PATHINFO_EXTENSION) ?: 'jpg',
        };

        $tmpPath = tempnam(sys_get_temp_dir(), 'blogcover_');
        if ($tmpPath === false) {
            $this->warn('  could not create a temp file for the cover download.');

            return null;
        }

        file_put_contents($tmpPath, $binary);
        $tmpPathWithExt = $tmpPath.'.'.$extension;
        rename($tmpPath, $tmpPathWithExt);

        $filename = "{$translationKey}-{$locale}.{$extension}";

        try {
            $uploaded = new UploadedFile($tmpPathWithExt, $filename, $contentType ?: null, null, true);

            return $imageUploads->storeUploadedImage(
                user: $author,
                file: $uploaded,
                kind: 'blog-cover',
                visibility: 'public',
                localStore: function (array $image) use ($author, $translationKey, $locale): MediaAsset {
                    $path = sprintf('blog/platform/%s-%s-%s.%s', $translationKey, $locale, Str::ulid(), $image['extension']);

                    $stored = \Illuminate\Support\Facades\Storage::disk('public')->put($path, $image['binary']);

                    if (! $stored) {
                        throw new RuntimeException('Local cover store failed.');
                    }

                    return MediaAsset::query()->create([
                        'user_id' => $author->getKey(),
                        'disk' => 'public',
                        'path' => $path,
                        'original_name' => $image['original_name'],
                        'mime_type' => $image['mime_type'],
                        'size_bytes' => $image['size_bytes'],
                        'kind' => 'blog-cover',
                        'metadata' => $image['metadata'],
                    ]);
                },
            );
        } catch (\Throwable $e) {
            $this->warn("  cover processing failed ({$url}): ".$e::class);

            return null;
        } finally {
            @unlink($tmpPathWithExt);
        }
    }
}
