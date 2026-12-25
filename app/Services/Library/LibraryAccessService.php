<?php

namespace App\Services\Library;

use App\Enums\LibraryAccessLevel;
use App\Models\LibraryBook;
use App\Models\User;

/**
 * The only entitlement decision point in the module. The catalogue payload, the detail
 * page, the reader route and the open endpoint all call this and none of them
 * re-decides; a second copy of this logic is a finding.
 *
 * Every branch below fails closed. A null subscription, a null plan, an empty feature
 * collection and an unreadable access level each deny, because an absent value read as a
 * permissive one is what turns a gate into decoration.
 */
class LibraryAccessService
{
    public const FEATURE_KEY = 'library';

    public function isEntitled(?User $user, ?LibraryBook $book): bool
    {
        if (! $book instanceof LibraryBook || ! $user instanceof User) {
            return false;
        }

        if ($this->canManage($user)) {
            return true;
        }

        if (! $book->isPublished()) {
            return false;
        }

        if ($book->accessLevel() === LibraryAccessLevel::Free) {
            return true;
        }

        return $this->hasLibraryFeature($user);
    }

    /**
     * Publication state is part of entitlement, not a listing filter: a withdrawn book
     * must be denied on the reader and on every endpoint, not merely hidden from the grid.
     */
    public function isReadable(?User $user, ?LibraryBook $book): bool
    {
        if (! $book instanceof LibraryBook || $book->pages_count === null) {
            return false;
        }

        return $this->isEntitled($user, $book);
    }

    /**
     * How many pages a guest may read of this book, or null when there is no preview.
     *
     * Null is the answer for every reason there could be: no book, an unpublished book,
     * a null `pages_count`, the module or the preview flag off, a `paid` title, and a
     * viewer who is entitled to the whole book anyway. A `paid` book gives a guest
     * nothing — every title is free today, and a future paid one must not leak five
     * pages because this gate was written loosely.
     *
     * `isEntitled()` and `isReadable()` are deliberately untouched: they remain the
     * full-read decision and a guest keeps failing them. This is a second, smaller
     * entitlement, not a relaxation of the first.
     *
     * The `[1, 50]` clamp lives here and nowhere else. Unclamped, a `0` from the
     * environment would read as "previewable", mint `scope=pages:0`, be refused by the
     * CDN's parser and answer 503 to every guest while the flag looked on.
     */
    public function previewPages(?User $user, ?LibraryBook $book): ?int
    {
        if (! $book instanceof LibraryBook || $book->pages_count === null) {
            return null;
        }

        if (! (bool) config('edugames.library.enabled', false)) {
            return null;
        }

        if (! (bool) config('edugames.library.guest_preview.enabled', false)) {
            return null;
        }

        if (! $book->isPublished()) {
            return null;
        }

        if ($book->accessLevel() !== LibraryAccessLevel::Free) {
            return null;
        }

        if ($this->isEntitled($user, $book)) {
            return null;
        }

        $configured = max(1, min(50, (int) config('edugames.library.guest_preview.pages', 5)));

        return min($configured, (int) $book->pages_count);
    }

    public function canManage(?User $user): bool
    {
        return $user instanceof User && $user->can('viewAny', LibraryBook::class);
    }

    public function hasFeature(?User $user): bool
    {
        return $this->hasLibraryFeature($user);
    }

    /**
     * "Has an active subscription" is not evidence: every login is granted a free one, so
     * a presence test admits everyone. The plan must carry an explicit `library` feature
     * row that is unlimited or has a limit above zero, and a missing row denies on every
     * tier — the neighbouring metering service reads a missing row as unlimited on paid
     * plans, and copying that here would open the whole paid catalogue on one plan-editor
     * mistake.
     */
    private function hasLibraryFeature(?User $user): bool
    {
        if (! $user instanceof User) {
            return false;
        }

        $user->loadMissing('activeSubscription.plan.features');

        $plan = $user->activeSubscription?->plan;

        if ($plan === null) {
            return false;
        }

        return $plan->features
            ->contains(fn ($feature): bool => $feature->feature_key === self::FEATURE_KEY
                && ((bool) $feature->unlimited || (int) $feature->limit_value > 0));
    }
}
