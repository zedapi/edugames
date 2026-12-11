<?php

namespace App\Services\Library;

use App\Models\LibraryBook;
use App\Models\LibraryBookEvent;
use App\Models\MediaAsset;
use App\Models\User;
use App\Services\Media\CdnMediaClient;
use App\Support\MediaAssetUrl;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Mints one reading session: a page-scoped CDN credential, the reader's last page, and the
 * de-duplicated open event.
 *
 * The credential is `scope: pages`, never `document`. A `document` mint answers the page
 * path too, so it is the wider of the two and handing one to a browser would make every
 * page link a link to the PDF itself.
 */
class LibraryReaderService
{
    /**
     * The window every reading session shares, so two readers of one book inside it are
     * one mint. Also the takedown delay: a blocked asset keeps answering for at most this
     * long from the browser cache.
     */
    public const CACHE_SECONDS = 300;

    /**
     * Twice the window, because `exp` snaps **down** to the boundary: asking for exactly
     * one window can return a credential with almost no life left.
     */
    private const TTL_SECONDS = self::CACHE_SECONDS * 2;

    /**
     * `1` is the fit render and `2` the zoom tier, measured 2026-08-22 as the CDN's whole
     * allowed set: `s=3` is a `422`, not a larger render. An unlisted scale is a refusal,
     * never a fallback.
     */
    public const SCALES = [1, 2];

    public function __construct(
        private readonly CdnMediaClient $cdn,
        private readonly LibraryProgressService $progress,
    ) {}

    /**
     * @return array<string, mixed>|null
     */
    public function session(LibraryBook $book, ?User $viewer, ?int $previewPages = null): ?array
    {
        $template = $this->pageUrlTemplate($book, $previewPages);

        if ($template === null) {
            return null;
        }

        return [
            // The book's real length, even for a guest: the reader says "page 5 of 212",
            // because hiding the length makes the boundary feel like a broken book.
            'pagesCount' => (int) $book->pages_count,
            'previewPages' => $previewPages,
            'lastPage' => $this->progress->lastPage($book, $viewer),
            'scales' => self::SCALES,
            'pageUrlTemplate' => $template,
            // One writer for the renewal moment. The client holds no margin of its own —
            // two numbers that have to agree are two numbers that eventually will not.
            'renewAfter' => self::renewAfter($template),
        ];
    }

    /**
     * The mint is gated on the asset's own state, not only on the reader's: `signedUrl()`
     * takes a uuid and would happily mint for an asset the CDN has blocked, failed or
     * reported infected, and a bearer URL for withdrawn bytes is the one thing a short TTL
     * does not bound.
     */
    private function pageUrlTemplate(LibraryBook $book, ?int $previewPages = null): ?string
    {
        $asset = $book->pdfMedia;

        if (! $asset instanceof MediaAsset || ! MediaAssetUrl::cdnAssetIsServable($asset)) {
            return null;
        }

        $owner = new User;
        $owner->forceFill(['id' => (int) $asset->user_id]);

        // The controller already answers a null session with 503 and the reader retries;
        // letting the exception out would answer the same outage with a 500 the client
        // treats as permanent.
        try {
            // `pages:N` for a guest. The bound is inside the string the CDN signs, so it
            // cannot be edited out of the link, and the page route refuses `n > N`.
            // `pages` stays byte-identical for an account, so no minted link is voided.
            $scope = $previewPages === null ? 'pages' : 'pages:'.$previewPages;

            $url = $this->cdn->signedUrl($asset, $owner, self::TTL_SECONDS, self::CACHE_SECONDS, $scope);
        } catch (Throwable $exception) {
            Log::warning('library.reader.mint_failed', [
                'book_id' => (int) $book->getKey(),
                'exception' => $exception::class,
            ]);

            return null;
        }

        return $url === null ? null : self::insertPageSuffix($url);
    }

    /**
     * The CDN returns one `/s/{uuid}?…&sc=pages` URL and fetching it as given is a `403`.
     * The page suffix goes **before** the query string; appending it after produces a URL
     * that looks right and answers nothing.
     */
    private static function insertPageSuffix(string $url): ?string
    {
        $query = (string) parse_url($url, PHP_URL_QUERY);

        if ($query === '' || ! str_contains($query, 'sc=pages')) {
            return null;
        }

        $base = substr($url, 0, -(strlen($query) + 1));

        return $base.'/p/{n}.webp?'.$query.'&s={s}';
    }

    private static function renewAfter(string $url): ?int
    {
        parse_str((string) parse_url($url, PHP_URL_QUERY), $params);
        $exp = (int) ($params['exp'] ?? 0);

        return $exp > 0 ? $exp - CdnMediaClient::CACHE_MARGIN_SECONDS : null;
    }

    /**
     * One open per identity per book per day. The unique key is the de-duplication, not a
     * preceding read: a read-then-write window de-duplicates nothing under concurrency.
     * The counter goes through the query builder because Eloquent's `increment()` bumps
     * `updated_at`, and a view is not a change to the book.
     */
    public function recordOpen(LibraryBook $book, ?User $viewer, Request $request): void
    {
        $identity = $this->progress->identityKey($viewer, $request);

        if ($identity === null) {
            return;
        }

        DB::transaction(function () use ($book, $viewer, $request, $identity): void {
            $inserted = DB::table('library_book_events')->insertOrIgnore([
                'book_id' => $book->getKey(),
                'user_id' => $viewer?->getKey(),
                'identity_key' => $identity,
                'event_type' => LibraryBookEvent::TYPE_OPEN,
                'event_date' => LibraryBookEvent::dedupDateFor(LibraryBookEvent::TYPE_OPEN),
                'ip_hash' => self::hashValue($request->ip()),
                'user_agent_hash' => self::hashValue($request->userAgent()),
                'created_at' => now(),
            ]);

            if ($inserted > 0) {
                DB::table('library_books')->where('id', $book->getKey())->increment('views_count');
            }
        });
    }

    private static function hashValue(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' ? hash('sha256', $value) : null;
    }
}
