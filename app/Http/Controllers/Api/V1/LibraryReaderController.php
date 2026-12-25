<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\LibraryBook;
use App\Models\LibraryBookEvent;
use App\Models\LibraryBookSave;
use App\Services\Library\LibraryAccessService;
use App\Services\Library\LibraryPreviewQuota;
use App\Services\Library\LibraryProgressService;
use App\Services\Library\LibraryReaderService;
use App\Support\ApiResponse;
use App\Support\LibrarySupport;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\NotFoundHttpException;

class LibraryReaderController extends Controller
{
    public function __construct(
        private readonly LibraryAccessService $access,
        private readonly LibraryReaderService $reader,
        private readonly LibraryProgressService $progress,
        private readonly LibraryPreviewQuota $quota,
    ) {}

    /**
     * Mints one reading session. The credential inside it is page-scoped and expires, so
     * the client re-opens rather than holding it: entitlement withdrawn mid-read stops the
     * next mint, and the outstanding one lapses at `expiresAt`.
     */
    public function open(Request $request, LibraryBook $book): JsonResponse
    {
        $this->ensureEnabled();

        $viewer = $request->user();
        $previewPages = $this->access->previewPages($viewer, $book);

        // A guest's bounded preview is a second, smaller entitlement. A `paid`,
        // unpublished or page-less title gives one nothing, so this stays 403 for them —
        // not a login wall, which is the flag-off answer and belongs to the middleware.
        if (! $this->access->isReadable($viewer, $book) && $previewPages === null) {
            return ApiResponse::error('library_forbidden', 'library.reader.forbidden', 403);
        }

        if ($previewPages !== null) {
            $decision = $this->quota->decide($book, $request);

            // A count that could not be taken never falls through to a mint: the
            // credential would be bounded by nothing this request knows.
            if ($decision === LibraryPreviewQuota::DECISION_UNAVAILABLE) {
                return ApiResponse::error('library_unavailable', 'library.reader.unavailable', 503);
            }

            // Two refusals, two messages. A visitor with no durable identity has no day
            // to come back after, and the spent-day sentence would tell them a day they
            // never spent is spent.
            if ($decision === LibraryPreviewQuota::DECISION_UNBOUND) {
                return ApiResponse::error(
                    'library_preview_unbound',
                    'library.reader.preview_unbound',
                    429,
                    null,
                    ['gate' => ['reason' => 'preview_unbound']],
                );
            }

            if ($decision === LibraryPreviewQuota::DECISION_GATE) {
                return ApiResponse::error(
                    'library_preview_exhausted',
                    'library.reader.preview_exhausted',
                    429,
                    null,
                    ['gate' => [
                        'reason' => 'preview_quota',
                        'booksPerDay' => (int) config('edugames.library.guest_preview.books_per_day', 3),
                    ]],
                );
            }
        }

        $session = $this->reader->session($book, $viewer, $previewPages);

        if ($session === null) {
            return ApiResponse::error('library_unavailable', 'library.reader.unavailable', 503);
        }

        $this->reader->recordOpen($book, $viewer, $request);

        return ApiResponse::success('library_session_opened', 'library.reader.opened', $session);
    }

    public function progress(Request $request, LibraryBook $book): JsonResponse
    {
        $this->ensureEnabled();

        $viewer = $request->user();

        if ($viewer === null || ! $this->access->isReadable($viewer, $book)) {
            return ApiResponse::error('library_forbidden', 'library.reader.forbidden', 403);
        }

        try {
            $validated = $request->validate(['page' => ['required', 'integer', 'min:1']]);
        } catch (ValidationException $exception) {
            return ApiResponse::validation($exception);
        }

        $result = $this->progress->remember($book, $viewer, (int) $validated['page']);

        if ($result === null) {
            return ApiResponse::error('library_progress_refused', 'library.reader.progress_refused', 409);
        }

        return ApiResponse::success('library_progress_saved', 'library.reader.progress_saved', $result);
    }

    /**
     * The bookmark is a row, not a fold over the event log: folding raced on two concurrent
     * taps. The event row beside it is history and never the source of the current state.
     */
    public function save(Request $request, LibraryBook $book): JsonResponse
    {
        $this->ensureEnabled();

        $viewer = $request->user();

        if ($viewer === null) {
            return ApiResponse::error('library_forbidden', 'library.reader.forbidden', 403);
        }

        $identity = 'u:'.$viewer->getKey();

        $existing = LibraryBookSave::query()
            ->where('book_id', $book->getKey())
            ->where('identity_key', $identity)
            ->first();

        if ($existing === null && ! $this->access->isEntitled($viewer, $book)) {
            return ApiResponse::error('library_forbidden', 'library.reader.forbidden', 403);
        }

        try {
            $saved = DB::transaction(function () use ($book, $viewer, $identity, $existing): bool {
                if ($existing !== null) {
                    $existing->delete();

                    return false;
                }

                LibraryBookSave::query()->create([
                    'book_id' => $book->getKey(),
                    'user_id' => $viewer->getKey(),
                    'identity_key' => $identity,
                    'created_at' => now(),
                ]);

                return true;
            });
        } catch (UniqueConstraintViolationException) {
            return ApiResponse::success('library_book_saved', 'library.reader.saved', ['saved' => true]);
        }

        $eventType = $saved ? LibraryBookEvent::TYPE_SAVE : LibraryBookEvent::TYPE_UNSAVE;

        LibraryBookEvent::query()->create([
            'book_id' => $book->getKey(),
            'user_id' => $viewer->getKey(),
            'identity_key' => $identity,
            'event_type' => $eventType,
            'event_date' => LibraryBookEvent::dedupDateFor($eventType),
            'created_at' => now(),
        ]);

        return ApiResponse::success(
            $saved ? 'library_book_saved' : 'library_book_unsaved',
            $saved ? 'library.reader.saved' : 'library.reader.unsaved',
            ['saved' => $saved],
        );
    }

    private function ensureEnabled(): void
    {
        if (! LibrarySupport::isEnabled()) {
            throw new NotFoundHttpException;
        }
    }
}
