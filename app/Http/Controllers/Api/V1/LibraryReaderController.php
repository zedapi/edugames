<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\LibraryBook;
use App\Models\LibraryBookEvent;
use App\Models\LibraryBookSave;
use App\Services\Library\LibraryAccessService;
use App\Services\Library\LibraryProgressService;
use App\Services\Library\LibraryReaderService;
use App\Support\ApiResponse;
use App\Support\LibrarySupport;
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

        if (! $this->access->isReadable($viewer, $book)) {
            return ApiResponse::error('library_forbidden', 'library.reader.forbidden', 403);
        }

        $session = $this->reader->session($book, $viewer);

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

    public function annotations(Request $request, LibraryBook $book, int $page): JsonResponse
    {
        $this->authorizeAnnotations($request, $book, $page);

        $annotation = DB::table('library_page_annotations')->where('book_id', $book->getKey())
            ->where('user_id', $request->user()->getKey())->where('page', $page)->first(['strokes', 'revision']);

        return response()->json([
            'strokes' => $annotation === null ? [] : json_decode($annotation->strokes, true, 512, JSON_THROW_ON_ERROR),
            'revision' => $annotation === null ? 0 : (int) $annotation->revision,
        ])
            ->header('Cache-Control', 'private, no-store');
    }

    public function saveAnnotations(Request $request, LibraryBook $book, int $page): JsonResponse
    {
        $this->authorizeAnnotations($request, $book, $page);
        if (strlen($request->getContent()) > 512 * 1024) {
            abort(413);
        }
        $strokes = $request->input('strokes');
        if (is_array($strokes) && array_sum(array_map(
            static fn ($stroke): int => is_array($stroke) && is_array($stroke['points'] ?? null) ? count($stroke['points']) : 0,
            $strokes,
        )) > 20000) {
            throw ValidationException::withMessages(['strokes' => 'Too many points.']);
        }

        $validated = $request->validate([
            'revision' => ['required', 'integer', 'min:0'],
            'strokes' => ['present', 'array', 'list', 'max:200'],
            'strokes.*' => ['required', 'array:id,tool,points'],
            'strokes.*.id' => ['required', 'string', 'max:80', 'distinct'],
            'strokes.*.tool' => ['required', 'in:pen,marker'],
            'strokes.*.points' => ['required', 'array', 'list', 'min:1', 'max:500'],
            'strokes.*.points.*' => ['required', 'array', 'list', 'size:2'],
            'strokes.*.points.*.*' => ['required', 'numeric', 'min:0', 'max:1000'],
        ]);

        $revision = (int) $validated['revision'];
        $identity = ['book_id' => $book->getKey(), 'user_id' => $request->user()->getKey(), 'page' => $page];
        $strokesJson = json_encode($validated['strokes'], JSON_THROW_ON_ERROR);
        $written = $revision === 0
            ? DB::table('library_page_annotations')->insertOrIgnore($identity + [
                'strokes' => $strokesJson, 'revision' => 1, 'created_at' => now(), 'updated_at' => now(),
            ])
            : DB::table('library_page_annotations')->where($identity)->where('revision', $revision)->update([
                'strokes' => $strokesJson, 'revision' => $revision + 1, 'updated_at' => now(),
            ]);
        if ($written !== 1) {
            return response()->json(['conflict' => true], 409)->header('Cache-Control', 'private, no-store');
        }

        return response()->json(['saved' => true, 'revision' => $revision + 1])->header('Cache-Control', 'private, no-store');
    }

    private function authorizeAnnotations(Request $request, LibraryBook $book, int $page): void
    {
        $this->ensureEnabled();
        if (! $this->access->isReadable($request->user(), $book) || $page < 1 || $page > $book->pages_count) {
            throw new NotFoundHttpException;
        }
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
