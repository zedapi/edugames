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
     * row, and a missing row denies on every tier — the neighbouring metering service
     * reads a missing row as unlimited on paid plans, and copying that here would open the
     * whole paid catalogue on one plan-editor mistake.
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
            ->contains(fn ($feature): bool => $feature->feature_key === self::FEATURE_KEY);
    }
}
