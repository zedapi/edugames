<?php

namespace App\Services\Profile;

use App\Models\ContentSet;
use App\Models\OnlineQuizSubject;
use App\Models\SavedItem;
use App\Models\User;
use App\Services\Billing\FreeSubscriptionService;
use App\Services\Search\SearchDocumentIndexer;
use App\Support\AccountDeletionWindow;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * O-134: the single door every restore goes through — the holder's own password, their Google
 * identity, or support acting on a request. Each caller proves who is asking; this service owns
 * what a restore means and refuses everything outside the window.
 */
class AccountRestoreService
{
    public const VIA_PASSWORD = 'password';

    public const VIA_GOOGLE = 'google';

    public const VIA_SUPPORT = 'support';

    public function __construct(
        private readonly FreeSubscriptionService $freeSubscriptions,
        private readonly SearchDocumentIndexer $search,
        private readonly AccountDeletionService $deletions,
    ) {}

    /**
     * A closed account whose window is still open. Never an account an administrator deleted —
     * `self_erased_at` is the marker that the holder asked — and never an erased one, which no
     * longer has an identity to return to.
     */
    public function restorable(?User $user): bool
    {
        if (! $user instanceof User || ! AccountDeletionWindow::enabled()) {
            return false;
        }

        if (! $user->trashed() || $user->self_erased_at === null || $user->identity_erased_at !== null) {
            return false;
        }

        $closedAt = $user->deleted_at;

        return $closedAt instanceof Carbon && $closedAt->greaterThan(AccountDeletionWindow::closedBefore());
    }

    public function expiresAt(User $user): ?Carbon
    {
        $closedAt = $user->deleted_at;

        return $closedAt instanceof Carbon
            ? $closedAt->copy()->addDays(AccountDeletionWindow::windowDays())
            : null;
    }

    /**
     * Returns the restored account, or null when the window closed between the caller's check
     * and this call. Never throws for an ineligible account: every door treats null as "no such
     * account", so none of them becomes an oracle for which addresses were deleted.
     */
    public function restore(User $user, string $via): ?User
    {
        if (! $this->restorable($user)) {
            return null;
        }

        $userId = (int) $user->getKey();
        $closedAt = $user->self_erased_at;

        $restored = DB::transaction(function () use ($userId, $closedAt): ?User {
            $locked = User::query()->withTrashed()->whereKey($userId)->lockForUpdate()->first();

            if (! $locked instanceof User || ! $this->restorable($locked)) {
                return null;
            }

            $this->untrashClosedContent($userId, $closedAt);

            $locked->forceFill(['self_erased_at' => null]);
            $locked->restore();

            return $locked;
        });

        if (! $restored instanceof User) {
            return null;
        }

        try {
            $this->freeSubscriptions->restore($restored);
        } catch (Throwable $exception) {
            report($exception);
        }

        $this->reindex($userId);
        $this->deletions->flushCaches($userId);

        Log::info('profile.account_restored', ['user_id' => $userId, 'via' => $via]);

        return $restored;
    }

    /**
     * Only the rows this close trashed: they carry its own timestamp, so a set or a saved item
     * the holder had deleted themselves earlier stays deleted. The stamp has one-second
     * resolution, so a row the holder deleted inside the same second as the close comes back
     * with it — the narrower error, since the holder kept that content a second earlier.
     */
    private function untrashClosedContent(int $userId, ?Carbon $closedAt): void
    {
        if (! $closedAt instanceof Carbon) {
            return;
        }

        foreach (['content_sets' => 'owner_id', 'saved_items' => 'user_id'] as $table => $column) {
            if (! Schema::hasTable($table) || ! Schema::hasColumn($table, 'deleted_at')) {
                continue;
            }

            DB::table($table)
                ->where($column, $userId)
                ->where('deleted_at', $closedAt)
                ->update(['deleted_at' => null, 'updated_at' => now()]);
        }
    }

    /**
     * The close deleted this account's search rows, and `User` is not one of the eight models
     * the index observers watch, so nothing re-indexes them on its own.
     */
    private function reindex(int $userId): void
    {
        try {
            ContentSet::query()
                ->where('owner_id', $userId)
                ->with($this->search->eagerLoadsFor(ContentSet::class))
                ->each(fn (Model $set) => $this->search->indexModel($set));

            SavedItem::query()
                ->where('user_id', $userId)
                ->each(fn (Model $item) => $this->search->indexModel($item));

            if (Schema::hasTable('online_quiz_subjects')) {
                OnlineQuizSubject::query()
                    ->where('user_id', $userId)
                    ->with($this->search->eagerLoadsFor(OnlineQuizSubject::class))
                    ->each(fn (Model $subject) => $this->search->indexModel($subject));
            }
        } catch (Throwable $exception) {
            Log::warning('profile.account_restore_reindex_failed', [
                'user_id' => $userId,
                'exception' => $exception::class,
            ]);
        }
    }
}
