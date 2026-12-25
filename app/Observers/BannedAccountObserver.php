<?php

namespace App\Observers;

use App\Jobs\RefreshAuthorSearchDocumentsJob;
use App\Models\User;
use App\Support\BannedAccounts;
use Illuminate\Support\Facades\DB;

class BannedAccountObserver
{
    public function created(User $user): void
    {
        if ($user->isBanned()) {
            DB::afterCommit(static fn () => app(BannedAccounts::class)->forget());
        }
    }

    public function updated(User $user): void
    {
        if (! $user->wasChanged('is_ban')) {
            return;
        }

        $userId = (int) $user->getKey();

        DB::afterCommit(static function () use ($userId): void {
            app(BannedAccounts::class)->forget();
            RefreshAuthorSearchDocumentsJob::dispatch($userId);
        });
    }
}
