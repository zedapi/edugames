<?php

namespace App\Services\Library;

use App\Enums\LibraryAccessLevel;
use App\Enums\LibraryBookType;
use App\Exceptions\LibraryRefused;
use App\Models\EducationGrade;
use App\Models\LibraryBook;
use App\Models\LibraryBookGrade;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Media\CdnMediaClient;
use App\Services\Media\MediaUploadService;
use App\Services\Security\MalwareScanner;
use App\Support\CdnAssetMetadata;
use App\Support\LibrarySupport;
use App\Support\MediaAssetUrl;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

class LibraryBookManagementService
{
    public const PDF_KIND = 'library-pdf';

    public const COVER_KIND = 'library-cover';

    public function __construct(
        private readonly MediaUploadService $mediaUploads,
        private readonly MalwareScanner $malwareScanner,
        private readonly LibraryCdnReadMemo $cdnReads,
        private readonly CdnMediaClient $cdn,
    ) {}

    /**
     * @param  array<string, mixed>  $data
     */
    public function create(User $operator, array $data, ?UploadedFile $pdf, ?UploadedFile $cover = null): LibraryBook
    {
        if (! $pdf instanceof UploadedFile) {
            throw new LibraryRefused('library_pdf_required');
        }

        $this->assertAccessLevelPermitted($data);

        $stored = [];

        try {
            $pdfAsset = $this->storePdf($operator, $pdf);
            $stored[] = $pdfAsset;

            $coverAsset = $cover instanceof UploadedFile ? $this->storeCover($operator, $cover) : null;
            if ($coverAsset instanceof MediaAsset) {
                $stored[] = $coverAsset;
            }

            return DB::transaction(function () use ($operator, $data, $pdfAsset, $coverAsset): LibraryBook {
                $language = $this->language($data);

                $book = LibraryBook::query()->create([
                    'public_id' => (string) Str::ulid(),
                    'slug' => $slug = $this->uniqueSlug((string) ($data['title'] ?? ''), $language),
                    'active_slug' => $slug,
                    'book_type' => $this->bookType($data)->value,
                    'access_level' => $this->accessLevel($data)->value,
                    'language' => $language,
                    'subject_id' => $data['subject_id'] ?? null,
                    'topic_id' => $data['topic_id'] ?? null,
                    'title' => trim((string) ($data['title'] ?? '')),
                    'description' => $this->nullableText($data['description'] ?? null),
                    'authors' => $this->authors($data['authors'] ?? null),
                    'publisher' => $this->nullableText($data['publisher'] ?? null),
                    'publish_year' => $this->publishYear($data['publish_year'] ?? null),
                    'isbn' => $this->nullableText($data['isbn'] ?? null),
                    'source_url' => $this->sourceUrl($data['source_url'] ?? null),
                    'rights_note' => $this->nullableText($data['rights_note'] ?? null),
                    'pdf_media_id' => $pdfAsset->getKey(),
                    'cover_media_id' => $coverAsset?->getKey(),
                    'pages_count' => $this->pagesFrom($pdfAsset),
                    'import_reference' => $this->nullableText($data['import_reference'] ?? null),
                    // Publishing is a deliberate act, and a book with an unknown page
                    // count cannot be published at all.
                    'is_active' => false,
                    'sort_order' => (int) ($data['sort_order'] ?? 0),
                    'created_by_id' => $operator->getKey(),
                ]);

                $this->syncGrades($book, $data['grade_ids'] ?? []);

                return $book;
            });
        } catch (Throwable $exception) {
            // Nothing is committed, so every file this call stored is an orphan.
            foreach ($stored as $asset) {
                $this->discard($asset);
            }

            throw $exception;
        }
    }

    /**
     * @param  array<string, mixed>  $data
     */
    public function update(
        User $operator,
        LibraryBook $book,
        array $data,
        ?UploadedFile $pdf = null,
        ?UploadedFile $cover = null,
        bool $removeCover = false,
    ): LibraryBook {
        // Only a level the caller actually asked for is judged: an absent key leaves the
        // stored level alone, so refusing over the `paid` an absent key normalises to would
        // refuse a save nobody asked for.
        if (array_key_exists('access_level', $data)) {
            $this->assertAccessLevelPermitted($data);
        }

        $stored = [];
        $replaced = [];

        try {
            $pdfAsset = $pdf instanceof UploadedFile ? $this->storePdf($operator, $pdf) : null;
            if ($pdfAsset instanceof MediaAsset) {
                $stored[] = $pdfAsset;
            }

            $coverAsset = $cover instanceof UploadedFile ? $this->storeCover($operator, $cover) : null;
            if ($coverAsset instanceof MediaAsset) {
                $stored[] = $coverAsset;
            }

            $pdfIdForCount = $pdfAsset instanceof MediaAsset ? (int) $pdfAsset->getKey() : $book->pdf_media_id;
            $countAsset = $pdfIdForCount === null
                ? null
                : $this->pdfProjection(MediaAsset::query()->find($pdfIdForCount));
            $derivedPages = $this->pagesFrom($countAsset);

            $book = DB::transaction(function () use ($book, $data, $pdfAsset, $coverAsset, $removeCover, $pdfIdForCount, $countAsset, $derivedPages, &$replaced): LibraryBook {
                // `?? null` cannot tell "cleared" from "not sent", so a caller passing a
                // partial array wiped the description, the authors and both provenance
                // columns. Only a key that is actually present is written — the same rule
                // the grade sync below already applies.
                $optional = [
                    'subject_id' => fn (mixed $value): mixed => $value,
                    'topic_id' => fn (mixed $value): mixed => $value,
                    'description' => fn (mixed $value): ?string => $this->nullableText($value),
                    'authors' => fn (mixed $value): ?array => $this->authors($value),
                    'publisher' => fn (mixed $value): ?string => $this->nullableText($value),
                    'publish_year' => fn (mixed $value): ?int => $this->publishYear($value),
                    'isbn' => fn (mixed $value): ?string => $this->nullableText($value),
                    'source_url' => fn (mixed $value): ?string => $this->sourceUrl($value),
                    'rights_note' => fn (mixed $value): ?string => $this->nullableText($value),
                ];

                // The two enum columns follow the same rule. Reading them from an absent key
                // would resolve `access_level` to the restrictive `paid` — correct as a
                // fallback, wrong as an edit: a partial payload would refuse the save on a
                // level the operator never chose.
                $attributes = [
                    'book_type' => array_key_exists('book_type', $data)
                        ? $this->bookType($data)->value
                        : $book->type()->value,
                    'access_level' => array_key_exists('access_level', $data)
                        ? $this->accessLevel($data)->value
                        : $book->accessLevel()->value,
                    'title' => trim((string) ($data['title'] ?? $book->title)),
                    'sort_order' => (int) ($data['sort_order'] ?? $book->sort_order),
                ];

                foreach ($optional as $column => $cast) {
                    if (array_key_exists($column, $data)) {
                        $attributes[$column] = $cast($data[$column]);
                    }
                }

                // The slug is frozen at creation: recomputing it from the title on every
                // edit changes the URL and breaks every external link and share.

                if ($pdfAsset instanceof MediaAsset) {
                    if ($book->pdf_media_id !== null) {
                        $replaced[] = (int) $book->pdf_media_id;
                    }

                    $attributes['pdf_media_id'] = $pdfAsset->getKey();
                }

                if ($pdfIdForCount !== null) {
                    $attributes['pages_count'] = $derivedPages;
                }

                if ($coverAsset instanceof MediaAsset) {
                    if ($book->cover_media_id !== null) {
                        $replaced[] = (int) $book->cover_media_id;
                    }

                    $attributes['cover_media_id'] = $coverAsset->getKey();
                } elseif ($removeCover && $book->cover_media_id !== null) {
                    // An empty file input still posts its key as null, so "the key is
                    // present" cannot mean "cleared" — only this explicit flag can.
                    $replaced[] = (int) $book->cover_media_id;
                    $attributes['cover_media_id'] = null;
                }

                $book->fill($attributes);

                // `publish()` guards the gate on the way in; without the same check here an
                // edit walks a listed book back out through it, clearing both provenance
                // fields while `is_active` stays true. Read after `fill()`, so the test is
                // against the state about to be written rather than the stored one.
                if ($book->is_active === true && ! $this->hasProvenance($book)) {
                    throw new LibraryRefused('library_book_provenance_missing');
                }

                if ($book->is_active === true && $book->pages_count === null) {
                    throw new LibraryRefused($this->pageCountRefusal($countAsset, null) ?? 'library_book_not_ready');
                }

                $book->save();

                if (array_key_exists('grade_ids', $data)) {
                    $this->syncGrades($book, $data['grade_ids'] ?? []);
                }

                return $book->refresh();
            });

            // Only after commit: a rolled-back update must leave the old file in place.
            foreach ($replaced as $assetId) {
                $this->discard(MediaAsset::query()->find($assetId));
            }

            return $book;
        } catch (Throwable $exception) {
            foreach ($stored as $asset) {
                $this->discard($asset);
            }

            throw $exception;
        }
    }

    /**
     * Publishing is refused until the asset has settled and reported its length: null
     * renders as "unknown", and a reader cannot be clamped against an unknown count.
     */
    public function publish(LibraryBook $book): LibraryBook
    {
        $asset = $book->pdf_media_id === null
            ? null
            : $this->pdfProjection(MediaAsset::query()->find($book->pdf_media_id));
        $pages = $this->pagesFrom($asset);
        $refusal = $this->pageCountRefusal($asset, $pages);

        if ($refusal !== null) {
            throw new LibraryRefused($refusal);
        }

        // D-03 is the reason a title may not be charged for; this is the reason a
        // title may not be listed at all. A published book with neither a source URL
        // nor a rights note cannot answer where it came from when a takedown arrives.
        if (! $this->hasProvenance($book)) {
            throw new LibraryRefused('library_book_provenance_missing');
        }

        $book->forceFill([
            'pages_count' => $pages,
            'is_active' => true,
        ])->save();

        return $book;
    }

    public function unpublish(LibraryBook $book): LibraryBook
    {
        $book->forceFill(['is_active' => false])->save();

        return $book;
    }

    /**
     * Soft delete releases the slug for reuse; `slug` itself is frozen so the record
     * keeps the name it was published under.
     */
    public function softDelete(LibraryBook $book): string
    {
        DB::transaction(function () use ($book): void {
            $book->forceFill(['is_active' => false, 'active_slug' => null])->save();
            $book->delete();
        });

        $outcome = $this->blockStoredFiles($book);
        $book->forceFill([
            'takedown_outcome' => $outcome,
            'takedown_attempted_at' => now(),
        ])->save();

        return $outcome;
    }

    public function liftBlock(LibraryBook $book): string
    {
        $book->loadMissing(['pdfMedia', 'coverMedia']);
        $marks = [];

        foreach ([$book->pdfMedia, $book->coverMedia] as $asset) {
            if (! $asset instanceof MediaAsset) {
                continue;
            }

            if (MediaAssetUrl::cdnTerminalUnusable((array) data_get($asset->metadata, 'cdn')) !== 'blocked') {
                continue;
            }

            try {
                $result = $this->cdn->unblock($asset);
            } catch (Throwable) {
                $marks[] = 'incomplete';

                continue;
            }

            if ($result['status'] === 422 || $result['edge_purge'] !== 'ok') {
                $marks[] = 'incomplete';

                continue;
            }

            $this->projectCdn($asset, $result['media']);
            $marks[] = 'lifted';
        }

        $outcome = $marks === [] || in_array('incomplete', $marks, true) ? 'incomplete' : 'lifted';
        $book->forceFill([
            'takedown_outcome' => $outcome,
            'takedown_attempted_at' => now(),
        ])->save();

        return $outcome;
    }

    public function forceDelete(LibraryBook $book): void
    {
        $book->loadMissing(['pdfMedia', 'coverMedia']);
        $assets = array_values(array_filter(
            [$book->pdfMedia, $book->coverMedia],
            static fn (mixed $asset): bool => $asset instanceof MediaAsset,
        ));

        foreach ($assets as $asset) {
            $this->mediaUploads->deleteAssetFile($asset, false);
        }

        DB::transaction(function () use ($book, $assets): void {
            foreach ($assets as $asset) {
                $asset->forceDelete();
            }

            $book->forceDelete();
        });
    }

    private function blockStoredFiles(LibraryBook $book): string
    {
        $book->loadMissing(['pdfMedia', 'coverMedia']);
        $marks = [];

        foreach ([$book->pdfMedia, $book->coverMedia] as $asset) {
            if (! $asset instanceof MediaAsset) {
                continue;
            }

            $marks[] = $this->blockOne($asset);
        }

        if (in_array('incomplete', $marks, true)) {
            return 'incomplete';
        }

        if (in_array('successful', $marks, true)) {
            return 'successful';
        }

        return 'nothing_served';
    }

    private function blockOne(MediaAsset $asset): string
    {
        try {
            $result = $this->cdn->block($asset);
        } catch (Throwable) {
            return 'incomplete';
        }

        if ($result['status'] === 422) {
            return 'nothing_served';
        }

        if ($result['edge_purge'] !== 'ok') {
            return 'incomplete';
        }

        $this->projectCdn($asset, $result['media']);

        return 'successful';
    }

    /**
     * @param  array<string, mixed>  $media
     */
    private function projectCdn(MediaAsset $asset, array $media): void
    {
        if (! array_key_exists('status', $media)) {
            return;
        }

        $metadata = (array) $asset->metadata;
        $metadata['cdn'] = CdnAssetMetadata::project($media, (array) data_get($asset->metadata, 'cdn', []));
        $asset->forceFill(['metadata' => $metadata])->save();
    }

    /**
     * A restore cannot assume its old slug is still free: the constraint released on
     * delete may have been taken since, so it re-slugs rather than failing on the index.
     */
    public function restore(LibraryBook $book): LibraryBook
    {
        return DB::transaction(function () use ($book): LibraryBook {
            $book->restore();
            $book->forceFill(['active_slug' => $this->uniqueSlug($book->title, $book->language, $book->getKey())])->save();

            return $book->refresh();
        });
    }

    /**
     * The page count is the CDN's, not ours: the media object carries `pages` for a PDF,
     * on a private asset too, so no rasteriser is provisioned to read it.
     */
    public function pagesFrom(?MediaAsset $asset): ?int
    {
        $pages = data_get($asset?->metadata, 'cdn.pages');

        return is_numeric($pages) && (int) $pages > 0 ? (int) $pages : null;
    }

    public function displayedPageCount(LibraryBook $book): ?int
    {
        $asset = $book->pdf_media_id === null
            ? null
            : $this->pdfProjection(MediaAsset::query()->find($book->pdf_media_id));

        return $this->pagesFrom($asset);
    }

    public function needsPageCountRefresh(LibraryBook $book): bool
    {
        if ($book->pdf_media_id === null) {
            return false;
        }

        $asset = MediaAsset::query()->find($book->pdf_media_id);

        return $asset instanceof MediaAsset && ! $this->projectionIsSettled($asset);
    }

    public function backfillPageCount(LibraryBook $book, bool $apply): string
    {
        $asset = $book->pdf_media_id === null
            ? null
            : $this->pdfProjection(MediaAsset::query()->find($book->pdf_media_id));
        $pages = $this->pagesFrom($asset);

        if ($pages === null) {
            return $this->pageCountRefusal($asset, null) === 'library_book_pages_unreadable'
                ? 'unreadable'
                : 'pending';
        }

        if (! $apply) {
            return 'would_update';
        }

        if ($book->pages_count !== null && (int) $book->pages_count === $pages) {
            return 'unchanged';
        }

        $book->forceFill(['pages_count' => $pages])->save();

        return 'updated';
    }

    private function pdfProjection(?MediaAsset $asset): ?MediaAsset
    {
        if (! $asset instanceof MediaAsset) {
            return null;
        }

        if ($this->projectionIsSettled($asset)) {
            return $asset;
        }

        $assetId = (int) $asset->getKey();

        if ($this->cdnReads->has($assetId)) {
            return $this->cdnReads->get($assetId);
        }

        $fresh = $this->mediaUploads->refreshCdnState($asset);
        $this->cdnReads->put($assetId, $fresh);

        return $fresh;
    }

    private function projectionIsSettled(MediaAsset $asset): bool
    {
        $cdn = (array) data_get($asset->metadata, 'cdn');

        if (MediaAssetUrl::cdnStateIsServable($cdn['status'] ?? null, $cdn['scan_status'] ?? null)) {
            return true;
        }

        return MediaAssetUrl::cdnTerminalUnusable($cdn) !== null;
    }

    private function pageCountRefusal(?MediaAsset $asset, ?int $pages): ?string
    {
        if (! $asset instanceof MediaAsset) {
            return 'library_book_not_ready';
        }

        $cdn = (array) data_get($asset->metadata, 'cdn');
        $servable = MediaAssetUrl::cdnStateIsServable($cdn['status'] ?? null, $cdn['scan_status'] ?? null);

        if ($servable && $pages !== null) {
            return null;
        }

        if ($servable || MediaAssetUrl::cdnTerminalUnusable($cdn) !== null) {
            return 'library_book_pages_unreadable';
        }

        return 'library_book_not_ready';
    }

    private function storePdf(User $operator, UploadedFile $file): MediaAsset
    {
        return $this->storeAsset($operator, $file, self::PDF_KIND);
    }

    private function storeCover(User $operator, UploadedFile $file): MediaAsset
    {
        return $this->storeAsset($operator, $file, self::COVER_KIND);
    }

    private function storeAsset(User $operator, UploadedFile $file, string $kind): MediaAsset
    {
        $this->malwareScanner->assertClean($file);

        $asset = $this->mediaUploads->storeUploadedFile(
            refuseUnusable: true,
            user: $operator,
            file: $file,
            kind: $kind,
            // Private whatever the access level: a book flipped to paid, deactivated or
            // withdrawn must not keep a permanent public URL the application cannot revoke.
            visibility: 'private',
            // The library never falls back to local storage. Two existing callers of this
            // closure write to the public disk, and a book on the public disk is the one
            // outcome this module exists to prevent.
            localStore: static fn (): MediaAsset => throw new LibraryRefused('library_requires_cdn'),
        );

        try {
            $this->malwareScanner->assertStoredAssetIsClean($asset);
        } catch (Throwable $exception) {
            $this->discard($asset);

            throw $exception;
        }

        return $asset;
    }

    private function discard(?MediaAsset $asset): void
    {
        if (! $asset instanceof MediaAsset) {
            return;
        }

        $this->mediaUploads->deleteAssetFile($asset);
        $asset->forceDelete();
    }

    /**
     * @param  array<int, mixed>|mixed  $gradeIds
     */
    private function syncGrades(LibraryBook $book, mixed $gradeIds): void
    {
        $ids = collect(is_array($gradeIds) ? $gradeIds : [])
            ->map(static fn (mixed $id): int => (int) $id)
            ->filter(static fn (int $id): bool => $id > 0)
            ->unique()
            ->values();

        LibraryBookGrade::query()->where('book_id', $book->getKey())->delete();

        if ($ids->isEmpty()) {
            return;
        }

        // Resolved from the grade row, not from the request: the denormalised number has
        // exactly one writer.
        $numbers = EducationGrade::query()->whereIn('id', $ids)->pluck('number', 'id');

        foreach ($ids as $id) {
            if (! $numbers->has($id)) {
                continue;
            }

            LibraryBookGrade::query()->create([
                'book_id' => $book->getKey(),
                'grade_id' => $id,
                'grade_number' => $numbers->get($id) === null ? null : (int) $numbers->get($id),
            ]);
        }
    }

    /**
     * Transliteration can reduce a fully Cyrillic title to nothing, so the fallback base
     * is deterministic and non-empty rather than an empty slug that collides with itself.
     */
    private function uniqueSlug(string $title, string $language, ?int $ignoreId = null): string
    {
        $base = Str::slug(Str::limit(trim($title), 180, ''));

        if ($base === '') {
            $base = 'kitob';
        }

        $slug = $base;
        $suffix = 1;

        while ($this->slugTaken($slug, $language, $ignoreId)) {
            $slug = $base.'-'.(++$suffix);
        }

        return $slug;
    }

    private function slugTaken(string $slug, string $language, ?int $ignoreId): bool
    {
        return LibraryBook::query()
            ->where('language', $language)
            ->where('active_slug', $slug)
            ->when($ignoreId !== null, fn ($query) => $query->whereKeyNot($ignoreId))
            ->exists();
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function language(array $data): string
    {
        $language = strtolower(trim((string) ($data['language'] ?? '')));
        $allowed = array_keys((array) config('content_languages', []));

        return in_array($language, $allowed, true) ? $language : 'uz';
    }

    /**
     * @param  array<string, mixed>  $data
     */
    private function bookType(array $data): LibraryBookType
    {
        return LibraryBookType::tryNormalize($data['book_type'] ?? null) ?? LibraryBookType::Textbook;
    }

    /**
     * @param  array<string, mixed>  $data
     */
    /**
     * A paid title claims the platform may charge for that file. D-03 has not answered
     * whether these titles may be redistributed at all, so the level is refused rather
     * than quietly downgraded: a silent `free` would hide what the operator asked for.
     *
     * @param  array<string, mixed>  $data
     */
    /**
     * Unconditional on purpose: `create()` writes whatever `accessLevel()` resolves, and an
     * absent key resolves to `paid`, so skipping the check for a missing key would be a way
     * to store the gated level. `update()` is the one caller that may skip it, and only
     * because it now leaves the stored level alone when the key is absent.
     */
    private function assertAccessLevelPermitted(array $data): void
    {
        if ($this->accessLevel($data) === LibraryAccessLevel::Paid && ! LibrarySupport::paidAccessEnabled()) {
            throw new LibraryRefused('library_paid_access_disabled');
        }
    }

    private function hasProvenance(LibraryBook $book): bool
    {
        return trim((string) $book->source_url) !== '' || trim((string) $book->rights_note) !== '';
    }

    private function accessLevel(array $data): LibraryAccessLevel
    {
        return LibraryAccessLevel::normalize($data['access_level'] ?? null);
    }

    /**
     * @return array<int, string>|null
     */
    private function authors(mixed $authors): ?array
    {
        $values = is_array($authors)
            ? $authors
            : (preg_split('/[\r\n,]+/u', (string) $authors) ?: []);

        $names = collect($values)
            ->map(static fn (mixed $name): string => trim((string) $name))
            ->filter(static fn (string $name): bool => $name !== '')
            ->unique(static fn (string $name): string => mb_strtolower($name))
            ->values()
            ->all();

        return $names === [] ? null : $names;
    }

    private function publishYear(mixed $year): ?int
    {
        $value = (int) $year;

        return $value >= 1900 && $value <= 2100 ? $value : null;
    }

    private function nullableText(mixed $value): ?string
    {
        $text = trim((string) $value);

        return $text === '' ? null : $text;
    }

    /**
     * Provenance, never rendered to a visitor. https only, because a takedown answer that
     * points at a plaintext origin is worth less than no answer.
     */
    private function sourceUrl(mixed $value): ?string
    {
        $url = trim((string) $value);

        if ($url === '' || ! str_starts_with(strtolower($url), 'https://')) {
            return null;
        }

        return filter_var($url, FILTER_VALIDATE_URL) === false ? null : Str::limit($url, 500, '');
    }

    /**
     * A cover is only ever displayed when its asset is usable; the same fail-closed rule
     * every other CDN-backed image goes through.
     */
    public function coverUrl(LibraryBook $book): ?string
    {
        return app(LibraryCoverUrlService::class)->forBook($book);
    }
}
