<?php

namespace App\Services\Library;

use App\Models\LibraryBook;
use App\Models\LibraryReadingProgress;
use App\Models\User;
use App\Support\GuestBinding;
use Illuminate\Http\Request;

/**
 * The progress row and the identity key the whole module writes against. One row per
 * `(book, identity_key)`, never an append-only log, and last write wins — the legacy
 * reader merged the server value with local storage on `max()`, so going back and
 * reopening jumped the reader forward.
 */
class LibraryProgressService
{
    /**
     * `u:<id>` for an account, `g:<hash of the durable guest cookie>` otherwise. Never a
     * session id: it is renewable, so a client that stores nothing gets a fresh identity
     * on every request and the de-duplication key bounds nothing.
     */
    public function identityKey(?User $user, Request $request): ?string
    {
        if ($user instanceof User) {
            return 'u:'.$user->getKey();
        }

        if (! $request->hasSession()) {
            return null;
        }

        // `existingHash()`, never `hash()`: `hash()` mints a binding and re-queues a
        // 400-day `Cookie::forever` on every call, so an open endpoint calling it would
        // roll the cookie's life forward on every page open and mint one for a guest who
        // carried none. Issuing belongs to the reader page's GET, once.
        $hash = GuestBinding::existingHash($request->session());

        return $hash === null ? null : 'g:'.$hash;
    }

    /**
     * Server progress is an account feature. A guest keeps its place in `sessionStorage`,
     * so no guest identity is minted to answer "where was I" and no guest row is written.
     */
    public function lastPage(LibraryBook $book, ?User $user): ?int
    {
        if (! $user instanceof User || $book->pages_count === null) {
            return null;
        }

        $row = LibraryReadingProgress::query()
            ->where('book_id', $book->getKey())
            ->where('identity_key', 'u:'.$user->getKey())
            ->first();

        return $row === null ? null : $this->clamp($book, $row->last_page);
    }

    /**
     * @return array{page: int}|null
     */
    public function remember(LibraryBook $book, User $user, int $page): ?array
    {
        // An absent page count is not "unbounded": a book whose length nobody knows has no
        // page to clamp against, so the write is refused rather than trusted.
        if ($book->pages_count === null) {
            return null;
        }

        $identity = 'u:'.$user->getKey();
        $page = $this->clamp($book, $page);

        $row = LibraryReadingProgress::query()
            ->where('book_id', $book->getKey())
            ->where('identity_key', $identity)
            ->first();

        // A ping that moves nothing still rewrites `updated_at`, and that column leads the
        // module's hottest index — a secondary-index delete and insert for a value that did
        // not move.
        if ($row !== null && $row->last_page === $page) {
            return ['page' => $page];
        }

        LibraryReadingProgress::query()->updateOrCreate(
            ['book_id' => $book->getKey(), 'identity_key' => $identity],
            ['user_id' => $user->getKey(), 'last_page' => $page],
        );

        return ['page' => $page];
    }

    private function clamp(LibraryBook $book, int $page): int
    {
        return max(1, min($page, (int) $book->pages_count));
    }
}
