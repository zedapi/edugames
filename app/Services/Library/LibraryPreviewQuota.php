<?php

namespace App\Services\Library;

use App\Models\LibraryBook;
use App\Models\LibraryBookEvent;
use App\Support\GuestBinding;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * How many distinct books a guest may preview in one local day.
 *
 * The counter is `library_book_events`, the table that is already the source of truth —
 * not a second counter in Redis. A Redis key that disagrees with the rows fails open,
 * and `recordOpen()` returns void, so no caller could ever learn which of the two was
 * right.
 *
 * Two bounds, two different aggregates:
 *
 * - per binding, `count(*)`: the dedup unique key already gives one row per book per
 *   identity per day, so rows and distinct books are the same number here;
 * - per address, `count(*)` over guest rows only: `ip_hash` is not in that unique key,
 *   so a client that rotates its cookie writes a new row for the same book — which is
 *   exactly the behaviour the address ceiling exists to bound. Counting distinct books
 *   instead could never exceed the size of the corpus and the ceiling would be inert.
 *
 * Both queries exclude the book being opened. `open()` is also the credential-renewal
 * call, so a guest who has spent the cap must still be able to keep reading the book in
 * their hands, and to re-open a book they already read today.
 */
class LibraryPreviewQuota
{
    public const DECISION_ALLOW = 'allow';

    public const DECISION_GATE = 'gate';

    public const DECISION_UNAVAILABLE = 'unavailable';

    /**
     * `allow`, `gate`, or `unavailable` when a count could not be taken.
     *
     * A failed count never falls through to a mint: the credential it would hand out is
     * unbounded by anything this class knows, which is the one outcome the cap exists to
     * prevent.
     */
    public function decide(LibraryBook $book, Request $request): string
    {
        $identity = $request->hasSession()
            ? GuestBinding::existingHash($request->session())
            : null;

        if ($identity === null) {
            // The live vocabulary is `allow` / `refuse`, and an unrecognised value reads
            // as `refuse` here rather than as the permissive arm: the reader page issues
            // a binding before the open POST, so a real browser never lands here.
            return $this->unboundBehaviour() === 'allow'
                ? self::DECISION_ALLOW
                : self::DECISION_GATE;
        }

        $perBinding = (int) config('edugames.library.guest_preview.books_per_day', 3);
        $perAddress = (int) config('edugames.library.guest_preview.books_per_day_ip', 2000);

        $bookId = (int) $book->getKey();
        $today = LibraryBookEvent::dedupDateFor(LibraryBookEvent::TYPE_OPEN);

        try {
            if ($perBinding > 0 && $this->bindingCount('g:'.$identity, $today, $bookId) >= $perBinding) {
                return self::DECISION_GATE;
            }

            if ($perAddress > 0) {
                $ipHash = self::hashValue($request->ip());

                // A request with no usable address is unbound in the same sense as one
                // with no cookie: `where ip_hash = null` matches nothing, so the count
                // would read 0 for ever and the ceiling would be silently inert.
                if ($ipHash === null) {
                    return $this->unboundBehaviour() === 'allow'
                        ? self::DECISION_ALLOW
                        : self::DECISION_GATE;
                }

                if ($this->addressCount($ipHash, $today, $bookId) >= $perAddress) {
                    return self::DECISION_GATE;
                }
            }
        } catch (Throwable $exception) {
            Log::warning('library.preview.quota_unavailable', [
                'book_id' => $bookId,
                'exception' => $exception::class,
            ]);

            return self::DECISION_UNAVAILABLE;
        }

        return self::DECISION_ALLOW;
    }

    private function bindingCount(string $identityKey, ?string $today, int $bookId): int
    {
        return (int) DB::table('library_book_events')
            ->where('identity_key', $identityKey)
            ->where('event_type', LibraryBookEvent::TYPE_OPEN)
            ->where('event_date', $today)
            ->where('book_id', '!=', $bookId)
            ->count();
    }

    private function addressCount(string $ipHash, ?string $today, int $bookId): int
    {
        return (int) DB::table('library_book_events')
            ->where('ip_hash', $ipHash)
            ->where('event_type', LibraryBookEvent::TYPE_OPEN)
            ->where('event_date', $today)
            ->whereNull('user_id')
            ->where('book_id', '!=', $bookId)
            ->count();
    }

    private function unboundBehaviour(): string
    {
        return strtolower(trim((string) config('edugames.library.guest_preview.unbound_behaviour', 'refuse')))
            === 'allow' ? 'allow' : 'refuse';
    }

    private static function hashValue(?string $value): ?string
    {
        $value = trim((string) $value);

        return $value !== '' ? hash('sha256', $value) : null;
    }
}
